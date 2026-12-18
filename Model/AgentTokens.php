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

    public function available(): bool
    {
        if (! isset($this->container['pluginLoader'])) {
            return false;
        }
        $mcp = $this->pluginLoader->getPlugins()['McpServer'] ?? null;
        return $mcp && version_compare($mcp->getPluginVersion(), '0.5.0', '>=') && class_exists(TokenStore::class);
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
}
