<?php
namespace Kanboard\Plugin\Agents\Model;

use Kanboard\Core\Base;
use Kanboard\Model\UserModel;

// Read-only roster pages for MCP. Names its columns, so no credential column is ever read.
final class AgentRoster extends Base
{
    const MAX_LIMIT = 50;

    /** An owner's agents, newest first, or only $agentId. Deleted users are left out. */
    public function page(int $ownerId, int $limit, int $offset, ?int $agentId = null): array
    {
        $rows = $this->query($ownerId, $agentId)
            ->columns(AgentTable::TABLE.'.agent_user_id', AgentTable::TABLE.'.kind', AgentTable::TABLE.'.created_at',
                UserModel::TABLE.'.username', UserModel::TABLE.'.name', UserModel::TABLE.'.is_active')
            ->desc(AgentTable::TABLE.'.id')->limit($limit)->offset($offset)->findAll();
        $access = new AgentAccess($this->container);
        $agents = [];
        foreach ($rows as $row) {
            $id = (int) $row['agent_user_id'];
            $summary = $access->summary($id); // never reconciles: a read token may call this
            $agents[] = [
                'agent_user_id' => $id,
                'username' => $row['username'],
                'name' => (string) $row['name'],
                'kind' => $row['kind'],
                'is_active' => (int) $row['is_active'] === 1,
                'created_at' => (int) $row['created_at'],
                'all_projects' => $summary['all'],
                'all_projects_role' => $summary['role'],
                'projects' => $summary['projects'],
                'made_projects' => $summary['made'],
            ];
        }
        $total = $this->query($ownerId, $agentId)->count();
        $next = $offset + count($agents);
        return ['agents' => $agents, 'total' => $total, 'next_offset' => $agents !== [] && $next < $total ? $next : null];
    }

    public function activeCount(int $ownerId): int
    {
        return $this->query($ownerId)->eq(UserModel::TABLE.'.is_active', 1)->count();
    }

    private function query(int $ownerId, ?int $agentId = null)
    {
        $query = $this->db->table(AgentTable::TABLE)->join(UserModel::TABLE, 'id', 'agent_user_id')
            ->eq(AgentTable::TABLE.'.owner_user_id', $ownerId)->notNull(UserModel::TABLE.'.id');
        return $agentId === null ? $query : $query->eq(AgentTable::TABLE.'.agent_user_id', $agentId);
    }
}
