<?php
namespace Kanboard\Plugin\Agents\Model;

use Kanboard\Core\Base;
use Kanboard\Core\Security\Role;
use McpServerVendor\PHPAgents\Mcp\Server\ToolError;

final class McpProvisioning extends Base
{
    public function owner(): ?int
    {
        $token = (int) ($this->container['mcpServerTokenId'] ?? 0);
        if ($token < 1 || ($this->container['mcpServerTokenScope'] ?? null) !== 'write' || ! $this->userSession->isLogged()) {
            return null;
        }
        $roster = new AgentTable($this->container);
        $actor = (int) $this->userSession->getId();
        $row = $roster->getByAgent($actor);
        if ((int) ($row['provision_token_id'] ?? 0) !== $token) {
            return null;
        }
        $owner = (int) $row['owner_user_id'];
        $agent = $this->userModel->getById($actor);
        $human = $this->userModel->getById($owner);
        if (empty($agent['is_active']) || ! in_array($agent['role'], [Role::APP_USER, Role::APP_MANAGER], true)
            || $row['mcp_owner_grant'] !== AgentTokens::grant($owner, $agent['role'])
            || empty($human['is_active']) || ! in_array($human['role'], [Role::APP_USER, Role::APP_MANAGER, Role::APP_ADMIN], true)
            || $roster->isAgent($owner)) {
            return null;
        }
        return $owner;
    }

    public function create(array $args): array
    {
        $owner = $this->owner();
        if ($owner === null) {
            throw new ToolError('The owner has not authorized agent creation for this credential.');
        }
        $kind = $args['kind'] ?? null;
        $label = $args['label'] ?? '';
        if (! is_string($kind) || HarnessCatalog::get($kind) === null || ! is_string($label)
            || strlen($label) > 100 || preg_match('/[[:cntrl:]]/', $label)) {
            throw new ToolError('Choose a listed harness and a single-line label of at most 100 bytes.', -32602);
        }
        $result = (new AgentProvisioner($this->container))->create($owner, $kind, trim($label), issueApiToken: false);
        $id = $result['agent_user_id'];
        $this->logger->info("Agents: user {$this->userSession->getId()} created agent $id for owner $owner over MCP");
        return ['agent_user_id' => $id, 'username' => $result['username']];
    }
}
