<?php
namespace Kanboard\Plugin\Agents\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\Agents\Model\AgentTokens;
use Kanboard\Plugin\Agents\Model\Params;
use Kanboard\Plugin\McpServer\Auth\TokenStore;

final class AgentTokenController extends BaseController
{
    private const EXPIRY_DAYS = ['7', '30', '90', '365', ''];

    public function index(): void
    {
        $agent = $this->agent($this->request->getStringParam('agent_user_id'));
        $store = new TokenStore($this->db);
        $tokens = $store->forUser($agent['id']);
        $replaceId = $this->request->getStringParam('replace_id');
        $replace = $replaceId === '' ? null : $this->ownedToken($tokens, $replaceId);
        $this->response->withHeader('Cache-Control', 'no-store');
        $this->response->html($this->helper->layout->app('Agents:tokens/index', [
            'title' => t('MCP tokens'),
            'agent' => $agent,
            'tokens' => $tokens,
            'canDelegate' => $this->canDelegate($agent),
            'owner' => $agent['admin'] ? $this->userModel->getById($agent['owner_user_id'])['username'] ?? null : null,
            'replace' => $replace,
            'nonce' => $store->issueNonce($this->userSession->getId()),
            'form' => ['name' => $replace['name'] ?? '', 'scope' => $replace['scope'] ?? 'read', 'expiry' => '30'],
            'expiryDays' => self::EXPIRY_DAYS,
        ]));
    }

    public function create(): void
    {
        $values = $this->postValues();
        $agent = $this->agent($values['agent_user_id'] ?? null);
        $actor = $this->userSession->getId();
        $store = new TokenStore($this->db);
        $replace = isset($values['replace_id'])
            ? $this->ownedToken($store->forUser($agent['id']), $values['replace_id'])
            : null;
        $nonce = $values['nonce'] ?? null;
        if (! is_string($nonce) || ! $store->consumeNonce($actor, $nonce)) {
            $this->flash->failure(t('This form has expired or was already submitted. Check the token list before trying again.'));
            $this->back($agent);
            return;
        }

        $days = $values['expiry'] ?? null;
        $name = $values['name'] ?? null;
        $scope = $values['scope'] ?? null;
        if (! is_string($name) || ! is_string($scope) || ! in_array($days, self::EXPIRY_DAYS, true)) {
            throw new AccessForbiddenException();
        }
        $expiresAt = $days === '' ? null : time() + (int) $days * 86400;
        try {
            $issued = $store->issue($agent['id'], $name, $scope, $expiresAt);
        } catch (\Exception $error) {
            $this->flash->failure(t('Unable to create the MCP token. Check the name (1–64 bytes), scope and token limit (%d per agent).', TokenStore::MAX_PER_USER));
            $this->back($agent);
            return;
        }

        $this->logger->info("Agents: user $actor created MCP token {$issued['id']} ($scope) for agent {$agent['id']}");
        $this->response->withHeader('Cache-Control', 'no-store');
        $this->response->html($this->helper->layout->app('Agents:tokens/created', [
            'title' => t('MCP token created'),
            'agent' => $agent,
            'replace' => $replace,
            'token' => $issued['token'],
            'name' => $name,
            'scope' => $scope,
            'expiresAt' => $expiresAt,
        ]));
    }

    public function confirmRevoke(): void
    {
        $agent = $this->agent($this->request->getStringParam('agent_user_id'));
        $store = new TokenStore($this->db);
        $token = $this->ownedToken($store->forUser($agent['id']), $this->request->getStringParam('token_id'));
        $this->response->html($this->helper->layout->app('Agents:tokens/revoke', [
            'title' => t('Revoke MCP token'),
            'agent' => $agent,
            'token' => $token,
        ]));
    }

    public function revoke(): void
    {
        $values = $this->postValues();
        $agent = $this->agent($values['agent_user_id'] ?? null);
        $store = new TokenStore($this->db);
        $token = $this->ownedToken($store->forUser($agent['id']), $values['token_id'] ?? null);
        if ($store->revoke((int) $token['id'], $agent['id'])) {
            $actor = $this->userSession->getId();
            $this->logger->info("Agents: user $actor revoked MCP token {$token['id']} for agent {$agent['id']}");
            $this->flash->success(t('MCP token revoked.'));
        } else {
            $this->flash->failure(t('MCP token not found.'));
        }
        $this->back($agent);
    }

    private function canDelegate(array $agent): bool
    {
        return $agent['owner_allowed'] && (int) $this->userSession->getId() === $agent['owner_user_id']
            && ! (new \Kanboard\Plugin\Agents\Model\AgentTable($this->container))->isAgent($agent['owner_user_id'])
            && version_compare($this->pluginLoader->getPlugins()['McpServer']->getPluginVersion(), '0.7.0', '>=');
    }

    public function provision(): void
    {
        $values = $this->postValues();
        $agent = $this->agent($values['agent_user_id'] ?? null);
        $allow = $values['allow'] ?? null;
        if (! $this->canDelegate($agent) || ! in_array($allow, ['0', '1'], true)) {
            throw new AccessForbiddenException();
        }
        $tokens = (new TokenStore($this->db))->forUser($agent['id']);
        $token = $this->ownedToken($tokens, $values['token_id'] ?? null);
        $id = (int) $token['id'];
        if ($token['scope'] !== 'write' || ($token['expires_at'] !== null && $token['expires_at'] <= time())) {
            throw new AccessForbiddenException();
        }
        $query = $this->db->table('agents')->eq('id', $agent['roster_id'])->eq('agent_user_id', $agent['id'])
            ->eq('owner_user_id', $agent['owner_user_id'])->eq('mcp_owner_grant', AgentTokens::grant($agent['owner_user_id'], $agent['role']));
        if ($allow === '0') {
            $query->eq('provision_token_id', $id);
        }
        if (! $query->update(['provision_token_id' => $allow === '1' ? $id : 0])) {
            throw new AccessForbiddenException();
        }
        $this->logger->info("Agents: owner {$agent['owner_user_id']} set agent creation for token $id to $allow");
        $this->flash->success(t('Agent creation permission updated. Refresh the MCP connection.'));
        $this->back($agent);
    }

    private function ownedToken(array $tokens, $value): array
    {
        $id = Params::id($value);
        foreach ($tokens as $token) {
            if ((int) $token['id'] === $id) {
                return $token;
            }
        }
        throw new AccessForbiddenException();
    }

    private function postValues(): array
    {
        // Kanboard checks the form CSRF token in getValues() and strips it on success.
        if (! $this->request->isPost() || ($values = $this->request->getValues()) === []) {
            throw new AccessForbiddenException();
        }
        return $values;
    }

    private function back(array $agent): void
    {
        $this->response->redirect($this->helper->url->to('AgentTokenController', 'index', [
            'plugin' => 'Agents', 'agent_user_id' => $agent['id'],
        ]));
    }

    public function ownerAccess(): void
    {
        $values = $this->postValues();
        $agent = $this->agent($values['agent_user_id'] ?? null);
        if (! $agent['admin'] || Params::id($values['owner_user_id'] ?? null) !== $agent['owner_user_id']
            || ($values['role'] ?? null) !== $agent['role'] || ! in_array($values['allow'] ?? null, ['0', '1'], true)) {
            throw new AccessForbiddenException();
        }
        $grant = $values['allow'] === '1' ? AgentTokens::grant($agent['owner_user_id'], $agent['role']) : '';
        $saved = $this->db->table('agents')->eq('id', $agent['roster_id'])->eq('owner_user_id', $agent['owner_user_id'])
            ->eq('agent_user_id', $agent['id'])->update(['mcp_owner_grant' => $grant, 'provision_token_id' => 0]);
        if ($saved) {
            $actor = $this->userSession->getId();
            $this->logger->info("Agents: admin $actor set MCP management for owner {$agent['owner_user_id']} on agent {$agent['id']} to {$values['allow']}");
            $this->flash->success(t('Owner access updated. Existing tokens are unchanged.'));
        } else {
            $this->flash->failure(t('Unable to update owner access.'));
        }
        $this->back($agent);
    }

    private function agent($value): array
    {
        $id = Params::id($value);
        $agent = (new AgentTokens($this->container))->accounts($id)[$id] ?? null;
        if (! $agent) {
            throw new AccessForbiddenException();
        }
        return $agent;
    }
}
