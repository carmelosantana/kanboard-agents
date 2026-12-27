<?php
namespace Kanboard\Plugin\Agents\Model;

use Kanboard\Core\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\McpServer\Auth\TokenStore;

final class AgentTokens extends Base
{
    public static function grant(int $ownerId, string $role): string
    {
        return $ownerId.':'.$role;
    }

    /** @param string $version the McpServer release that has what the caller needs */
    public function available(string $version = '0.5.0'): bool
    {
        if (! isset($this->container['pluginLoader'])) {
            return false;
        }
        $mcp = $this->pluginLoader->getPlugins()['McpServer'] ?? null;
        return $mcp && version_compare($mcp->getPluginVersion(), $version, '>=') && class_exists(TokenStore::class);
    }

    // Both the roster and McpServer's profile use this policy, including at submit time.
    public function accounts(?int $agentId = null): array
    {
        if (! $this->available()) {
            return [];
        }
        $actor = $this->userModel->getById($this->userSession->getId());
        if (empty($actor['is_active']) || ! in_array($actor['role'], [Role::APP_ADMIN, Role::APP_MANAGER, Role::APP_USER], true)) {
            return [];
        }
        $admin = $this->userSession->isAdmin() && $actor['role'] === Role::APP_ADMIN;
        $query = $this->db->table('agents')
            ->columns('agents.id AS roster_id', 'provision_token_id', 'owner_user_id', 'mcp_owner_grant', 'users.id', 'users.username', 'users.role')
            ->join('users', 'id', 'agent_user_id')->eq('users.is_active', 1)
            ->in('users.role', [Role::APP_USER, Role::APP_MANAGER])->asc('users.username');
        if (! $admin) {
            $query->eq('owner_user_id', (int) $actor['id']);
        }
        if ($agentId !== null) {
            $query->eq('agent_user_id', $agentId);
        }
        $accounts = [];
        foreach ($query->findAll() as $agent) {
            $id = (int) $agent['id'];
            $owner = (int) $agent['owner_user_id'];
            $allowed = $agent['mcp_owner_grant'] === self::grant($owner, $agent['role']);
            if ($admin || $allowed) {
                $accounts[$id] = ['id' => $id, 'username' => $agent['username'], 'role' => $agent['role'],
                    'owner_user_id' => $owner, 'roster_id' => (int) $agent['roster_id'],
                    'admin' => $admin, 'owner_allowed' => $allowed,
                    'provision_token_id' => (int) $agent['provision_token_id']];
            }
        }
        return $accounts;
    }

    /**
     * The agents a machine key of this owner may act as: username by user id. McpServer asks on every call, so this
     * reads no session. An administrator gets no exception for other people's agents, and no agent with
     * administrator rights is ever returned.
     */
    public function machineAccounts(int $ownerId, ?int $agentId = null): array
    {
        $owner = $this->userModel->getById($ownerId);
        if (empty($owner['is_active']) || ! in_array($owner['role'], [Role::APP_ADMIN, Role::APP_MANAGER, Role::APP_USER], true)
            || (new AgentTable($this->container))->isAgent($ownerId)) {
            return [];
        }
        $query = $this->db->table('agents')
            ->columns('mcp_owner_grant', 'users.id', 'users.username', 'users.role')
            ->join('users', 'id', 'agent_user_id')->eq('users.is_active', 1)->eq('owner_user_id', $ownerId)
            ->in('users.role', [Role::APP_USER, Role::APP_MANAGER])->asc('users.username');
        if ($agentId !== null) {
            $query->eq('agent_user_id', $agentId);
        }
        $accounts = [];
        foreach ($query->findAll() as $agent) {
            if ($owner['role'] === Role::APP_ADMIN || $agent['mcp_owner_grant'] === self::grant($ownerId, $agent['role'])) {
                $accounts[(int) $agent['id']] = $agent['username'];
            }
        }
        return $accounts;
    }
}
