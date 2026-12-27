<?php
namespace Kanboard\Plugin\Agents\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\Agents\Model\AgentAccess;
use Kanboard\Plugin\Agents\Model\AgentProvisioner;
use Kanboard\Plugin\Agents\Model\FaviconCache;
use Kanboard\Plugin\Agents\Model\HarnessCatalog;
use Kanboard\Plugin\Agents\Model\AgentTable;
use Kanboard\Plugin\Agents\Model\AgentTokens;

class AgentController extends BaseController
{
    public function index()
    {
        $table = new AgentTable($this->container);
        $isAdmin = $this->userSession->isAdmin();
        $tokens = new AgentTokens($this->container);
        $access = new AgentAccess($this->container);
        $access->reconcileOwner((int) $this->userSession->getId()); // fresh counts for the owner's own agents
        $rows = $isAdmin ? $table->getAll() : $table->getByOwner($this->userSession->getId());

        // Decorate with the agent user's active state and project access for display.
        foreach ($rows as &$r) {
            $u = $this->userModel->getById((int) $r['agent_user_id']);
            $r['username']  = $u['username'] ?? '(deleted)';
            $r['is_active'] = isset($u['is_active']) ? (int) $u['is_active'] : 0;
            $r['access']    = $access->summary((int) $r['agent_user_id']);
        }
        unset($r);

        $this->response->html($this->helper->layout->app('Agents:agent/index', [
            'title'    => t('My Agents'),
            'agents'   => $rows,
            'is_admin' => $isAdmin,
            'mcp_tokens' => $tokens->accounts(),
            'mcp_tokens_enabled' => $tokens->available(),
            'machines' => $tokens->available('0.9.0'),
            'users'    => $isAdmin ? $this->userModel->getActiveUsersList() : [],
            'custom_kinds' => $isAdmin ? $this->customKinds($rows) : [],
        ]));
    }

    /** Kinds on the roster that the catalogue doesn't know (adopted by hand or by API), A to Z, for the adopt dropdown. */
    private function customKinds(array $rows): array
    {
        $kinds = array_unique(array_filter(array_column($rows, 'kind'), fn ($k) => is_string($k) && HarnessCatalog::get($k) === null));
        sort($kinds);
        return array_values($kinds);
    }

    public function create()
    {
        $this->checkCSRFForm();
        $values = $this->request->getValues();
        $kind = isset($values['kind']) ? preg_replace('/[^a-z0-9-]/', '', strtolower($values['kind'])) : '';
        if ($kind === '') {
            $this->flash->failure(t('Pick an agent kind.'));
            $this->response->redirect($this->helper->url->to('AgentController', 'index', ['plugin' => 'Agents']));
            return;
        }
        $label = isset($values['label']) ? trim($values['label']) : '';
        $result = (new AgentProvisioner($this->container))->create($this->userSession->getId(), $kind, $label);

        $base = rtrim($this->helper->url->base(), '/');
        $this->response->withHeader('Cache-Control', 'no-store');
        $this->response->html($this->helper->layout->app('Agents:agent/created', [
            'title'    => t('Agent created'),
            'result'   => $result,
            'mcp_tokens' => (new AgentTokens($this->container))->accounts($result['agent_user_id']),
            'endpoint' => $base.'/jsonrpc.php',
        ]));
    }

    /** POST from a My Agents row: the "All my projects" switch and its role. */
    public function access()
    {
        $this->checkCSRFForm();
        $values = $this->request->getValues(); // read once: getValues() strips csrf_token as it reads
        $agentId = (int) ($values['agent_user_id'] ?? 0);
        if (! (new AgentProvisioner($this->container))->canManage($agentId, $this->userSession->getId(), $this->userSession->isAdmin())) {
            throw new AccessForbiddenException();
        }
        $all = ! empty($values['all_projects']);
        $role = (string) ($values['role'] ?? '');
        $s = (new AgentAccess($this->container))->set($agentId, $all, $role);
        $name = $this->userModel->getById($agentId)['username'] ?? '';

        if ($s === null) {
            $this->flash->failure(t('Pick Viewer, Member or Manager.'));
        } elseif ($s['all']) {
            $this->flash->success(t('%s now has all your projects as %s (%d projects).', $name, AgentAccess::roleLabel($s['role']), $s['projects']));
        } else {
            $this->flash->success(t('%s now has only the projects shared with it (%d projects).', $name, $s['projects']));
        }
        $this->response->redirect($this->helper->url->to('AgentController', 'index', ['plugin' => 'Agents']));
    }

    /** The confirmation shown (in Kanboard's modal) before Disable, warning that it cannot be undone here. */
    public function confirmDisable()
    {
        $agentId = $this->request->getIntegerParam('agent_user_id');
        if (! (new AgentProvisioner($this->container))->canManage($agentId, $this->userSession->getId(), $this->userSession->isAdmin())) {
            throw new AccessForbiddenException();
        }
        $user = $this->userModel->getById($agentId);
        $this->response->html($this->template->render('Agents:agent/disable', [
            'agent_user_id' => $agentId,
            'username'      => $user['username'] ?? '(deleted)',
        ]));
    }

    /** A harness's cached favicon, or its monogram badge when there is none (or ?monogram=1, the <img> fallback). Only catalogued URLs are ever fetched. */
    public function icon()
    {
        $kind = preg_replace('/[^a-z0-9-]/', '', strtolower((string) $this->request->getStringParam('kind')));
        $monogram = $this->request->getIntegerParam('monogram') === 1;
        $icon = $kind !== '' && ! $monogram ? (new FaviconCache($this->container))->get($kind) : null;
        $icon ??= ['body' => HarnessCatalog::monogram($kind), 'mime' => 'image/svg+xml'];

        $this->response->withContentType($icon['mime']);
        $this->response->withHeader('X-Content-Type-Options', 'nosniff');
        $this->response->withHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox");
        $this->response->withCache(86400);
        $this->response->withBody($icon['body']);
        $this->response->send();
    }

    public function disable()
    {
        $this->checkCSRFParam();
        $agentId = $this->request->getIntegerParam('agent_user_id');
        $result = (new AgentProvisioner($this->container))->disableOwned($agentId, (int) $this->userSession->getId(), $this->userSession->isAdmin());
        match ($result) {
            'not_allowed' => $this->flash->failure(t('Not allowed.')),
            'failed' => $this->flash->failure(t('Unable to disable this agent.')),
            default => $this->flash->success(t('Agent disabled.')),
        };
        $this->response->redirect($this->helper->url->to('AgentController', 'index', ['plugin' => 'Agents']));
    }

    /** Admin-only: register an existing user as an agent of an owner (Kanboard #4882). */
    public function adopt()
    {
        $this->checkCSRFForm();
        $values = $this->request->getValues();
        $r = (new AgentProvisioner($this->container))->adopt(
            $values['agent_user_id'] ?? null,
            $values['owner_user_id'] ?? null,
            $values['kind'] ?? ''
        );
        if ($r['ok']) {
            $this->flash->success(t('Agent adopted.'));
        } else {
            $this->flash->failure(t('Adopt refused: %s.', $r['reason']));
        }
        $this->response->redirect($this->helper->url->to('AgentController', 'index', ['plugin' => 'Agents']));
    }
}
