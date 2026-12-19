<?php
namespace Kanboard\Plugin\Agents\Model;

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;
use Kanboard\Core\Security\Role;

// The handlers behind mcp-tools.json. Each one checks the caller itself: hiding a tool is not a permission.
final class McpProvisioning extends Base
{
    /** Active agents one owner may have before agent_create refuses. My Agents has no limit. */
    const MAX_ACTIVE_AGENTS = 50;

    /** The human who let this credential create agents, or null. */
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
            throw new AccessDeniedException();
        }
        $kind = $args['kind'] ?? null;
        $label = $args['label'] ?? '';
        if (! is_string($kind) || HarnessCatalog::get($kind) === null || ! is_string($label)
            || strlen($label) > 100 || preg_match('/[[:cntrl:]]/', $label)) {
            throw new \InvalidArgumentException('Choose a listed harness and a single-line label of at most 100 bytes.');
        }
        // ponytail: count then create, so parallel calls can overshoot by a few. Lock the owner row if that matters.
        if ((new AgentRoster($this->container))->activeCount($owner) >= self::MAX_ACTIVE_AGENTS) {
            throw new \InvalidArgumentException('This owner already has '.self::MAX_ACTIVE_AGENTS.' active agents. The owner can disable one, or create more in My Agents.');
        }
        $result = (new AgentProvisioner($this->container))->create($owner, $kind, trim($label), issueApiToken: false);
        $id = $result['agent_user_id'];
        $this->logger->info("Agents: user {$this->userSession->getId()} created agent $id for owner $owner over MCP");
        return ['agent_user_id' => $id, 'username' => $result['username'], 'manage_url' => $this->manageUrl()];
    }

    /** Whether to list a tool for the current credential. */
    public function isToolEnabled(string $tool): bool
    {
        return match ($tool) {
            'agent_create' => $this->owner() !== null,
            'agent_disable' => ($human = $this->human()) !== null && (new AgentTable($this->container))->getByOwner($human) !== [],
            default => true,
        };
    }

    public function roster(array $args): array
    {
        if (! $this->userSession->isLogged()) {
            throw new AccessDeniedException();
        }
        $limit = $args['limit'] ?? 25;
        $offset = $args['offset'] ?? 0;
        if (! is_int($limit) || $limit < 1 || $limit > AgentRoster::MAX_LIMIT || ! is_int($offset) || $offset < 0) {
            throw new \InvalidArgumentException('limit must be 1 to '.AgentRoster::MAX_LIMIT.' and offset 0 or more.');
        }
        $caller = (int) $this->userSession->getId();
        $approvedBy = $this->owner();
        $owner = $approvedBy ?? $this->human();
        $agent = null;
        if ($owner === null) { // an agent without the creation grant sees only itself
            $owner = (int) (new AgentTable($this->container))->getByAgent($caller)['owner_user_id'];
            $agent = $caller;
        }
        return (new AgentRoster($this->container))->page($owner, $limit, $offset, $agent)
            + ['can_create' => $approvedBy !== null, 'manage_url' => $this->manageUrl()];
    }

    public function disable(array $args): array
    {
        $human = $this->human();
        $username = $args['username'] ?? null;
        $agent = $human !== null && is_string($username) && $username !== '' ? $this->userModel->getByUsername($username) : null;
        // One answer for an unknown name, a person and someone else's agent. An administrator gets no extra reach here.
        $result = empty($agent) ? 'not_allowed'
            : (new AgentProvisioner($this->container))->disableOwned((int) $agent['id'], $human, false);
        if ($result === 'not_allowed') {
            throw new AccessDeniedException();
        }
        if ($result === 'failed') {
            throw new \RuntimeException('Failed to disable agent '.$agent['id']);
        }
        if ($result === 'disabled') {
            $this->logger->info("Agents: owner $human disabled agent {$agent['id']} over MCP");
        }
        return [
            'agent_user_id' => (int) $agent['id'],
            'username' => $agent['username'],
            'is_active' => false,
            'already_disabled' => $result === 'already_disabled',
            'note' => 'Its MCP tokens are refused while it is disabled, but they are not revoked: they work again if an administrator enables the account.',
        ];
    }

    public function wipMoveToDone(array $args): array
    {
        return $this->wipFix('move_to_done', $args);
    }

    public function wipAssign(array $args): array
    {
        return $this->wipFix('assign', $args);
    }

    private function wipFix(string $action, array $args): array
    {
        $result = (new WipFixService($this->container))->apply(
            $args['task_id'] ?? null, $action, $args['expected_date_modification'] ?? null, $args['assignee_id'] ?? null
        );
        if (($result['reason'] ?? null) === 'forbidden') {
            throw new AccessDeniedException();
        }
        return $result;
    }

    /** The signed-in user, unless it is an agent. */
    private function human(): ?int
    {
        $id = $this->userSession->isLogged() ? (int) $this->userSession->getId() : 0;
        return $id > 0 && ! (new AgentTable($this->container))->isAgent($id) ? $id : null;
    }

    private function manageUrl(): string
    {
        return $this->helper->url->to('AgentController', 'index', ['plugin' => 'Agents'], '', true);
    }
}
