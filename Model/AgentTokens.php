<?php
namespace Kanboard\Plugin\Agents\Model;

use Kanboard\Core\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\McpServer\Auth\TokenStore;

final class AgentTokens extends Base
{
    public function available(): bool
    {
        if (! $this->userSession->isAdmin() || ! isset($this->container['pluginLoader'])) {
            return false;
        }
        $mcp = $this->pluginLoader->getPlugins()['McpServer'] ?? null;
        if (! $mcp || version_compare($mcp->getPluginVersion(), '0.5.0', '<') || ! class_exists(TokenStore::class)) {
            return false;
        }
        // A signed-in administrator may have been demoted or disabled since opening the page.
        $actor = $this->userModel->getById($this->userSession->getId());
        return ! empty($actor['is_active']) && $actor['role'] === Role::APP_ADMIN;
    }
}
