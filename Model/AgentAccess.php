<?php
namespace Kanboard\Plugin\Agents\Model;

use Kanboard\Core\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Model\ProjectModel;
use Kanboard\Model\ProjectUserRoleModel;
use Kanboard\Model\UserModel;

/**
 * Project access for agents.
 *
 * "All my projects": the agent mirrors its owner's projects with one role, never above the owner's
 * own role on a project. Every row the switch adds is recorded in agent_project_grants, so turning
 * it off (or the owner losing a project) removes exactly those rows; shares made by hand are never
 * touched, and a granted row whose role was changed by hand stops being managed.
 *
 * Projects an agent makes (projects.owner_id = agent) always give its owner Manager.
 */
class AgentAccess extends Base
{
    const GRANTS = 'agent_project_grants';

    /** Assignable roles, lowest first. */
    const RANK = [Role::PROJECT_VIEWER => 1, Role::PROJECT_MEMBER => 2, Role::PROJECT_MANAGER => 3];

    public static function roleLabel(string $role): string
    {
        return match ($role) {
            Role::PROJECT_MANAGER => t('Manager'),
            Role::PROJECT_VIEWER  => t('Viewer'),
            default               => t('Member'),
        };
    }

    /**
     * Turn "All my projects" on or off for an agent and apply it now.
     *
     * @return array|null the agent's summary(), or null for an unknown role or a user that is not an agent
     */
    public function set(int $agentId, bool $all, string $role): ?array
    {
        if (! isset(self::RANK[$role]) || (new AgentTable($this->container))->getByAgent($agentId) === null) {
            return null;
        }
        $this->db->table(AgentTable::TABLE)->eq('agent_user_id', $agentId)->update([
            'all_projects'      => $all ? 1 : 0,
            'all_projects_role' => $role,
        ]);
        $this->reconcileAgent($agentId);
        return $this->summary($agentId);
    }

    /** Bring one agent's switch-granted rows in line with its owner's projects. */
    public function reconcileAgent(int $agentId): void
    {
        $row = (new AgentTable($this->container))->getByAgent($agentId);
        if ($row === null) {
            return;
        }

        $desired = [];
        $agent = $this->userModel->getById($agentId);
        if ((int) ($row['all_projects'] ?? 0) === 1 && (int) ($agent['is_active'] ?? 0) === 1) {
            $want = isset(self::RANK[$row['all_projects_role'] ?? '']) ? $row['all_projects_role'] : Role::PROJECT_MEMBER;
            foreach ($this->ownerRoles((int) $row['owner_user_id']) as $projectId => $ownerRole) {
                $desired[$projectId] = self::lower($want, $ownerRole);
            }
        }

        $grants = $this->db->hashtable(self::GRANTS)->eq('agent_user_id', $agentId)->getAll('project_id', 'role');
        $direct = $this->db->hashtable(ProjectUserRoleModel::TABLE)->eq('user_id', $agentId)->getAll('project_id', 'role');
        $roles = $this->projectUserRoleModel;

        foreach ($desired as $projectId => $role) {
            $granted = $grants[$projectId] ?? null;
            $current = $direct[$projectId] ?? null;
            if ($granted === null) {
                if ($current === null && $roles->addUser($projectId, $agentId, $role)) {
                    $this->db->table(self::GRANTS)->insert([
                        'agent_user_id' => $agentId, 'project_id' => $projectId, 'role' => $role, 'created_at' => time(),
                    ]);
                }
                continue; // a hand-made share stays as it is
            }
            if ($current === null) {
                $roles->addUser($projectId, $agentId, $role);
            } elseif ($current !== $granted) {
                $this->forget($agentId, $projectId); // changed by hand: no longer ours
                continue;
            } elseif ($current !== $role) {
                $roles->changeUserRole($projectId, $agentId, $role);
            }
            if ($granted !== $role) {
                $this->grant($agentId, $projectId)->update(['role' => $role]);
            }
        }

        foreach ($grants as $projectId => $granted) {
            if (isset($desired[$projectId])) {
                continue;
            }
            if (($direct[$projectId] ?? null) === $granted) {
                $roles->removeUser($projectId, $agentId);
            }
            $this->forget($agentId, (int) $projectId);
        }
    }

    /** Give the owner Manager on every project the agent made where the owner has no role yet. Returns how many. */
    public function ensureOwnerOnAgentProjects(int $agentId): int
    {
        $row = (new AgentTable($this->container))->getByAgent($agentId);
        if ($row === null) {
            return 0;
        }
        $ownerId = (int) $row['owner_user_id'];
        $added = 0;
        foreach ($this->db->table(ProjectModel::TABLE)->eq('owner_id', $agentId)->findAllByColumn('id') as $projectId) {
            if ($this->projectUserRoleModel->getUserRole((int) $projectId, $ownerId) === ''
                && $this->projectUserRoleModel->addUser((int) $projectId, $ownerId, Role::PROJECT_MANAGER)) {
                $added++;
            }
        }
        return $added;
    }

    /** Everything for one owner: their agents' projects, then every agent's switch. */
    public function reconcileOwner(int $ownerId): void
    {
        foreach ((new AgentTable($this->container))->getByOwner($ownerId) as $row) {
            $this->ensureOwnerOnAgentProjects((int) $row['agent_user_id']);
            $this->reconcileAgent((int) $row['agent_user_id']);
        }
    }

    /** @return array{all:bool,role:string,projects:int,made:int} */
    public function summary(int $agentId): array
    {
        $row = (new AgentTable($this->container))->getByAgent($agentId) ?? [];
        return [
            'all'      => (int) ($row['all_projects'] ?? 0) === 1,
            'role'     => isset(self::RANK[$row['all_projects_role'] ?? '']) ? $row['all_projects_role'] : Role::PROJECT_MEMBER,
            'projects' => count($this->projectUserRoleModel->getProjectsByUser($agentId)),
            'made'     => $this->db->table(ProjectModel::TABLE)->eq('owner_id', $agentId)->count(),
        ];
    }

    /** Projects made by any of the owner's agents, newest first, with the agent's username and kind. */
    public function madeByAgentsOf(int $ownerId): array
    {
        $agents = [];
        foreach ((new AgentTable($this->container))->getByOwner($ownerId) as $row) {
            $agents[(int) $row['agent_user_id']] = $row['kind'];
        }
        if ($agents === []) {
            return [];
        }
        $rows = $this->db->table(ProjectModel::TABLE)
            ->columns(ProjectModel::TABLE.'.id', ProjectModel::TABLE.'.name', ProjectModel::TABLE.'.is_private',
                ProjectModel::TABLE.'.is_active', ProjectModel::TABLE.'.owner_id', UserModel::TABLE.'.username AS agent_username')
            ->join(UserModel::TABLE, 'id', 'owner_id')
            ->in(ProjectModel::TABLE.'.owner_id', array_keys($agents))
            ->desc(ProjectModel::TABLE.'.id')
            ->findAll();
        foreach ($rows as &$r) {
            $r['kind'] = $agents[(int) $r['owner_id']];
        }
        return $rows;
    }

    /** project id => the owner's role there (direct, else through a group). */
    private function ownerRoles(int $ownerId): array
    {
        $roles = $this->db->hashtable(ProjectUserRoleModel::TABLE)->eq('user_id', $ownerId)->getAll('project_id', 'role');
        foreach (array_keys($this->projectGroupRoleModel->getProjectsByUser($ownerId)) as $projectId) {
            if (! isset($roles[$projectId])) {
                $roles[$projectId] = $this->projectGroupRoleModel->getUserRole($projectId, $ownerId);
            }
        }
        return array_filter($roles, fn ($r) => isset(self::RANK[$r]));
    }

    private static function lower(string $a, string $b): string
    {
        return self::RANK[$a] <= self::RANK[$b] ? $a : $b;
    }

    private function grant(int $agentId, int $projectId)
    {
        return $this->db->table(self::GRANTS)->eq('agent_user_id', $agentId)->eq('project_id', $projectId);
    }

    private function forget(int $agentId, int $projectId): void
    {
        $this->grant($agentId, $projectId)->remove();
    }
}
