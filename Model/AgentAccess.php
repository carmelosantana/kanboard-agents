<?php
namespace Kanboard\Plugin\Agents\Model;

use Kanboard\Core\Base;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Security\Role;
use Kanboard\Model\ProjectModel;
use Kanboard\Model\ProjectUserRoleModel;
use Kanboard\Model\UserModel;

/**
 * Project access for agents.
 *
 * "All my projects": the agent mirrors its owner's projects with one role, never above the owner's
 * own role on a project, and only while both the agent and its owner are active. Every row the
 * switch adds is recorded in agent_project_grants, so turning it off (or the owner losing a project)
 * removes exactly those rows; shares made by hand are never touched, and a granted row whose role was
 * changed by hand stops being managed. Each agent is reconciled in one transaction, and any failed
 * write rolls the whole pass back and throws.
 *
 * Projects an agent makes give its owner Manager. "Made" is agent_made_projects, written once when
 * the agent's createProject call returns; projects.owner_id is never trusted for this, since any
 * project manager can change it.
 */
class AgentAccess extends Base
{
    const GRANTS = 'agent_project_grants';
    const MADE = 'agent_made_projects';

    /** JSON-RPC procedures through which an agent creates a project. */
    const CREATE_PROCEDURES = ['createProject', 'createMyPrivateProject'];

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
     * Turn "All my projects" on or off for an agent and apply it now, in one transaction.
     *
     * @return array|null the agent's summary(), or null for an unknown role or a user that is not an agent
     */
    public function set(int $agentId, bool $all, string $role): ?array
    {
        if (! isset(self::RANK[$role]) || (new AgentTable($this->container))->getByAgent($agentId) === null) {
            return null;
        }
        $this->atomically(function () use ($agentId, $all, $role) {
            $ok = $this->db->table(AgentTable::TABLE)->eq('agent_user_id', $agentId)->update([
                'all_projects'      => $all ? 1 : 0,
                'all_projects_role' => $role,
            ]);
            self::must($ok, 'save the switch');
            $this->reconcileAgent($agentId);
        });
        return $this->summary($agentId);
    }

    /** Bring one agent's switch-granted rows in line with its owner's projects. Throws if any write fails. */
    public function reconcileAgent(int $agentId): void
    {
        $row = (new AgentTable($this->container))->getByAgent($agentId);
        if ($row === null) {
            return;
        }
        $ownerId = (int) $row['owner_user_id'];

        $desired = [];
        if ((int) ($row['all_projects'] ?? 0) === 1 && $this->isActive($agentId) && $this->isActive($ownerId)) {
            $want = isset(self::RANK[$row['all_projects_role'] ?? '']) ? $row['all_projects_role'] : Role::PROJECT_MEMBER;
            foreach ($this->ownerRoles($ownerId) as $projectId => $ownerRole) {
                $desired[$projectId] = self::lower($want, $ownerRole);
            }
        }

        $this->atomically(function () use ($agentId, $desired) {
            $grants = $this->db->hashtable(self::GRANTS)->eq('agent_user_id', $agentId)->getAll('project_id', 'role');
            $direct = $this->db->hashtable(ProjectUserRoleModel::TABLE)->eq('user_id', $agentId)->getAll('project_id', 'role');
            $roles = $this->projectUserRoleModel;

            foreach ($desired as $projectId => $role) {
                $granted = $grants[$projectId] ?? null;
                $current = $direct[$projectId] ?? null;
                if ($granted === null) {
                    if ($current === null) { // a hand-made share (current !== null) stays as it is
                        self::must($roles->addUser($projectId, $agentId, $role), 'add the agent to a project');
                        self::must($this->db->table(self::GRANTS)->insert([
                            'agent_user_id' => $agentId, 'project_id' => $projectId, 'role' => $role, 'created_at' => time(),
                        ]), 'record a grant');
                    }
                    continue;
                }
                if ($current === null) {
                    self::must($roles->addUser($projectId, $agentId, $role), 'restore a granted role');
                } elseif ($current !== $granted) {
                    $this->forget($agentId, $projectId); // changed by hand: no longer ours
                    continue;
                } elseif ($current !== $role) {
                    self::must($roles->changeUserRole($projectId, $agentId, $role), 'change a granted role');
                }
                if ($granted !== $role) {
                    self::must($this->grant($agentId, $projectId)->update(['role' => $role]), 'update a grant');
                }
            }

            foreach ($grants as $projectId => $granted) {
                if (isset($desired[$projectId])) {
                    continue;
                }
                if (($direct[$projectId] ?? null) === $granted) {
                    self::must($roles->removeUser($projectId, $agentId), 'remove a granted role');
                }
                $this->forget($agentId, (int) $projectId);
            }
        });
    }

    /** The highest project id now: taken before an agent's create call, so recordCreated() sees only what it made. */
    public function lastProjectId(): int
    {
        return (int) $this->db->table(ProjectModel::TABLE)->desc('id')->findOneColumn('id');
    }

    /**
     * After an agent's create call: record each project it made (id above $afterId, owned by the agent, the agent
     * its Manager) against its owner at that moment. Returns how many were recorded.
     */
    public function recordCreated(int $agentId, int $afterId): int
    {
        $row = (new AgentTable($this->container))->getByAgent($agentId);
        if ($row === null) {
            return 0;
        }
        $made = 0;
        $ids = $this->db->table(ProjectModel::TABLE)->gt('id', $afterId)->eq('owner_id', $agentId)->findAllByColumn('id');
        foreach ($ids as $projectId) {
            $projectId = (int) $projectId;
            if ($this->db->table(ProjectUserRoleModel::TABLE)->eq('project_id', $projectId)->eq('user_id', $agentId)
                    ->findOneColumn('role') !== Role::PROJECT_MANAGER
                || $this->db->table(self::MADE)->eq('project_id', $projectId)->exists()) {
                continue;
            }
            if ($this->db->table(self::MADE)->insert([
                'project_id' => $projectId, 'agent_user_id' => $agentId,
                'owner_user_id' => (int) $row['owner_user_id'], 'created_at' => time(),
            ])) {
                $made++;
            }
        }
        return $made;
    }

    /**
     * Give the owner Manager, once, on each project the agent made for them: if they already have a role
     * there it is kept. Either way the record is marked granted, so removing the owner later sticks.
     * Only while the agent still belongs to that owner and the owner is active. Returns how many were added.
     */
    public function ensureOwnerOnAgentProjects(int $agentId): int
    {
        $row = (new AgentTable($this->container))->getByAgent($agentId);
        if ($row === null) {
            return 0;
        }
        $ownerId = (int) $row['owner_user_id'];
        if (! $this->isActive($ownerId)) {
            return 0;
        }
        $added = 0;
        $ids = $this->db->table(self::MADE)->eq('agent_user_id', $agentId)->eq('owner_user_id', $ownerId)
            ->eq('granted_at', 0)->findAllByColumn('project_id');
        foreach ($ids as $projectId) {
            $projectId = (int) $projectId;
            $this->atomically(function () use ($projectId, $ownerId, &$added) {
                if ($this->projectUserRoleModel->getUserRole($projectId, $ownerId) === '') {
                    self::must($this->projectUserRoleModel->addUser($projectId, $ownerId, Role::PROJECT_MANAGER), 'add the owner');
                    $added++;
                }
                self::must($this->db->table(self::MADE)->eq('project_id', $projectId)->update(['granted_at' => time()]), 'mark the owner granted');
            });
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

    /** Public routes that act as a user found by their token, without a session. */
    const TOKEN_ROUTES = [['FeedController', 'user'], ['ICalendarController', 'user']];

    /**
     * Web requests (app.bootstrap, before authentication and authorization). An agent acting on this
     * request, signed in (an adopted agent can have a password) or through a user-token feed, is synced
     * every time and the request is refused if that fails. An owner's agents are synced at most once a
     * minute, best effort.
     */
    public function syncWebRequest(): void
    {
        // A user-token route acts as the token's user, whatever session the browser also sends.
        if ($this->isTokenRoute()) {
            $userId = $this->tokenRouteUserId();
            if ($userId !== 0 && (new AgentTable($this->container))->isAgent($userId)) {
                $this->syncAgentOrRefuse($userId);
            }
            return;
        }
        if (! $this->userSession->isLogged()) {
            return;
        }
        $userId = (int) $this->userSession->getId();
        if ((new AgentTable($this->container))->isAgent($userId)) {
            $this->syncAgentOrRefuse($userId);
            return;
        }
        if (time() - (int) session_get('agents_access_sync') < 60) {
            return;
        }
        session_set('agents_access_sync', time());
        try {
            $this->reconcileOwner($userId);
        } catch (\Throwable $e) {
            $this->logger->error('Agents access sync: '.$e->getMessage());
        }
    }

    /** auth.success: a sign-in during this request (password, remember-me, any provider) syncs an agent before authorization. */
    public function syncAfterSignIn(): void
    {
        if ($this->userSession->isLogged() && (new AgentTable($this->container))->isAgent((int) $this->userSession->getId())) {
            $this->syncAgentOrRefuse((int) $this->userSession->getId());
        }
    }

    /** Reconcile an agent; on failure sign it out and refuse this request (core answers 403). */
    private function syncAgentOrRefuse(int $agentId): void
    {
        try {
            $this->reconcileAgent($agentId);
        } catch (\Throwable $e) {
            $this->logger->error('Agents access sync failed, refusing the request: '.$e->getMessage());
            session_remove('user');
            throw new AccessForbiddenException(t('Agent project access could not be verified.'));
        }
    }

    private function isTokenRoute(): bool
    {
        return in_array([$this->router->getController(), $this->router->getAction()], self::TOKEN_ROUTES, true);
    }

    private function tokenRouteUserId(): int
    {
        $token = (string) $this->request->getStringParam('token');
        $user = $token === '' ? null : $this->userModel->getByToken($token);
        return (int) ($user['id'] ?? 0);
    }

    /** @return array{all:bool,role:string,projects:int,made:int} */
    public function summary(int $agentId): array
    {
        $row = (new AgentTable($this->container))->getByAgent($agentId) ?? [];
        return [
            'all'      => (int) ($row['all_projects'] ?? 0) === 1,
            'role'     => isset(self::RANK[$row['all_projects_role'] ?? '']) ? $row['all_projects_role'] : Role::PROJECT_MEMBER,
            'projects' => count($this->projectUserRoleModel->getProjectsByUser($agentId)),
            'made'     => $this->db->table(self::MADE)->eq('agent_user_id', $agentId)->count(),
        ];
    }

    /**
     * Projects the owner's agents made for them and that the owner can reach, newest first,
     * with the agent's username and kind.
     */
    public function madeByAgentsOf(int $ownerId): array
    {
        $agents = [];
        foreach ((new AgentTable($this->container))->getByOwner($ownerId) as $row) {
            $agents[(int) $row['agent_user_id']] = $row['kind'];
        }
        $reachable = $this->projectUserRoleModel->getProjectsByUser($ownerId);
        if ($agents === [] || $reachable === []) {
            return [];
        }
        $rows = $this->db->table(self::MADE)
            ->columns(ProjectModel::TABLE.'.id', ProjectModel::TABLE.'.name', ProjectModel::TABLE.'.is_private',
                ProjectModel::TABLE.'.is_active', self::MADE.'.agent_user_id', UserModel::TABLE.'.username AS agent_username')
            ->join(ProjectModel::TABLE, 'id', 'project_id')
            ->join(UserModel::TABLE, 'id', 'agent_user_id')
            ->eq(self::MADE.'.owner_user_id', $ownerId)
            ->in(self::MADE.'.agent_user_id', array_keys($agents))
            ->in(self::MADE.'.project_id', array_keys($reachable))
            ->desc(ProjectModel::TABLE.'.id')
            ->findAll();
        foreach ($rows as &$r) {
            $r['kind'] = $agents[(int) $r['agent_user_id']];
        }
        return $rows;
    }

    /** project id => [agent username, kind, owner id] for every recorded agent-made project (for the title icon). */
    public function madeIndex(): array
    {
        $index = [];
        $rows = $this->db->table(self::MADE)
            ->columns(self::MADE.'.project_id', self::MADE.'.owner_user_id', UserModel::TABLE.'.username', AgentTable::TABLE.'.kind')
            ->join(UserModel::TABLE, 'id', 'agent_user_id')
            ->join(AgentTable::TABLE, 'agent_user_id', 'agent_user_id')
            ->findAll();
        foreach ($rows as $r) {
            $index[(int) $r['project_id']] = ['username' => $r['username'], 'kind' => $r['kind'], 'owner_user_id' => (int) $r['owner_user_id']];
        }
        return $index;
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

    private function isActive(int $userId): bool
    {
        $user = $this->userModel->getById($userId);
        return ! empty($user) && (int) $user['is_active'] === 1;
    }

    /** Run $fn in a transaction this call owns (or the caller's, left for the caller to commit); roll back and rethrow on failure. */
    private function atomically(callable $fn): void
    {
        $owned = ! $this->db->getConnection()->inTransaction();
        $this->db->startTransaction();
        try {
            $fn();
            if ($owned) {
                $this->db->closeTransaction();
            }
        } catch (\Throwable $e) {
            $this->db->cancelTransaction();
            throw $e;
        }
    }

    private static function must($ok, string $what): void
    {
        if ($ok === false || $ok === null || $ok === 0) {
            throw new \RuntimeException('Agents access: could not '.$what);
        }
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
        self::must($this->grant($agentId, $projectId)->remove(), 'drop a grant');
    }
}
