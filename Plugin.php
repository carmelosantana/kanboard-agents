<?php
namespace Kanboard\Plugin\Agents;

use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Core\Translator;
use Kanboard\Plugin\Agents\Api\AgentAccessMiddleware;
use Kanboard\Plugin\Agents\Api\AgentsRosterProcedure;
use Kanboard\Plugin\Agents\Api\AgentsWipProcedure;
use Kanboard\Plugin\Agents\Model\AgentAccess;
use Kanboard\Plugin\Agents\Model\AgentTable;
use Kanboard\Plugin\Agents\Model\WipView;

class Plugin extends Base
{
    public function initialize(): void
    {
        // Entry points: avatar dropdown (My Agents + Work in progress), dashboard sidebar, header badge.
        $this->hook->on('template:header:dropdown', ['template' => 'Agents:header/dropdown']);
        $this->hook->on('template:dashboard:sidebar', ['template' => 'Agents:dashboard/sidebar']);
        $this->hook->on('template:layout:css', ['template' => 'plugins/Agents/Assets/badge.css']);
        $this->hook->on('template:project-permission:after-adduser', ['template' => 'Agents:project_permission/add_all']);
        $container = $this->container;
        // Harbor's app header has a status slot; without it the badge sits above the header.
        $this->hook->on('template:layout:top', [
            'template' => 'Agents:layout/badge',
            'callable' => function () use ($container) {
                return isset($container['harborShell'])
                    ? []
                    : ['wip_flagged' => (new WipView($container))->flaggedCount()];
            },
        ]);
        $this->hook->on('template:harbor:header:status', [
            'template' => 'Agents:layout/badge',
            'callable' => function () use ($container) {
                return ['wip_flagged' => (new WipView($container))->flaggedCount(), 'wip_in_header' => true];
            },
        ]);

        // Project access: agent-made projects get an icon and their own dashboard section.
        $this->hook->on('template:dashboard:project:before-title', [
            'template' => 'Agents:project/agent_icon',
            'callable' => function ($project = []) use ($container) {
                static $agents = null;
                if ($agents === null) {
                    $agents = [];
                    foreach ((new AgentTable($container))->getAll() as $row) {
                        $agents[(int) $row['agent_user_id']] = $row['kind'];
                    }
                }
                $ownerId = (int) ($project['owner_id'] ?? 0);
                if (! isset($agents[$ownerId])) {
                    return ['made_by' => null];
                }
                $user = $container['userModel']->getById($ownerId);
                return ['made_by' => ['username' => $user['username'] ?? '', 'kind' => $agents[$ownerId]]];
            },
        ]);
        $this->hook->on('template:dashboard:show:before-filter-box', [
            'template' => 'Agents:dashboard/agent_projects',
            'callable' => function ($user = []) use ($container) {
                return ['agent_projects' => (new AgentAccess($container))->madeByAgentsOf((int) ($user['id'] ?? 0))];
            },
        ]);
        // Keep "All my projects" and agent-made projects in step: web requests (an owner, at most once a minute)
        // here; API calls in AgentAccessMiddleware, which runs after core's API authentication.
        $this->on('app.bootstrap', function ($c) {
            if (! $c['userSession']->isLogged() || time() - (int) session_get('agents_access_sync') < 60) {
                return;
            }
            session_set('agents_access_sync', time());
            try {
                (new AgentAccess($c))->reconcileOwner((int) $c['userSession']->getId());
            } catch (\Throwable $e) {
                $c['logger']->error('Agents access sync: '.$e->getMessage());
            }
        });
        $this->api->getMiddlewareHandler()->withMiddleware(new AgentAccessMiddleware($this->container));

        // Routes: bare controller name + 'Agents' as the 4th arg.
        $this->route->addRoute('agents',         'AgentController', 'index',   'Agents');
        $this->route->addRoute('agents/create',  'AgentController', 'create',  'Agents');
        $this->route->addRoute('agents/access',  'AgentController', 'access',  'Agents');
        $this->route->addRoute('agents/disable', 'AgentController', 'disable', 'Agents');
        $this->route->addRoute('agents/disable/confirm', 'AgentController', 'confirmDisable', 'Agents');
        $this->route->addRoute('agents/icon/:kind', 'AgentController', 'icon', 'Agents');
        $this->route->addRoute('agents/adopt',   'AgentController', 'adopt',   'Agents');
        $this->route->addRoute('agents/project/add-all', 'AgentProjectController', 'addAll', 'Agents');
        $this->projectAccessMap->add('AgentProjectController', 'addAll', Role::PROJECT_MANAGER);
        $this->route->addRoute('wip',            'WipController',   'index',   'Agents');
        $this->route->addRoute('wip/fix',        'WipController',   'fix',     'Agents');

        // JSON-RPC: withObject so core wins any name clash (withCallback/withClassAndMethod would shadow core).
        $this->api->getProcedureHandler()->withObject(new AgentsRosterProcedure($this->container));
        $this->api->getProcedureHandler()->withObject(new AgentsWipProcedure($this->container));

        (new \Kanboard\Plugin\Agents\Subscriber\MoveProvenanceSubscriber($this->container))->register();
    }

    public function getPluginName(): string        { return 'Agents'; }
    public function getPluginDescription(): string { return t('Provision API-only agent users that drive Kanboard via MCP, and see their work in progress.'); }
    public function getPluginAuthor(): string      { return 'Carmelo Santana'; }
    public function getPluginVersion(): string     { return '0.7.1'; }
    public function getCompatibleVersion(): string { return '>=1.2.47'; }
}
