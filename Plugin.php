<?php
namespace Kanboard\Plugin\Agents;

use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Core\Translator;
use Kanboard\Plugin\Agents\Api\AgentAccessMiddleware;
use Kanboard\Plugin\Agents\Api\AgentsRosterProcedure;
use Kanboard\Plugin\Agents\Api\AgentsWipProcedure;
use Kanboard\Plugin\Agents\Model\AgentAccess;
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
        // Only the agent's owner and admins see which projects an agent made.
        $this->hook->on('template:dashboard:project:before-title', [
            'template' => 'Agents:project/agent_icon',
            'callable' => function ($project = []) use ($container) {
                static $made = null;
                $session = $container['userSession'];
                if (! $session->isLogged()) {
                    return ['made_by' => null];
                }
                $made ??= (new AgentAccess($container))->madeIndex();
                $m = $made[(int) ($project['id'] ?? 0)] ?? null;
                $visible = $m !== null && ($session->isAdmin() || $m['owner_user_id'] === (int) $session->getId());
                return ['made_by' => $visible ? $m : null];
            },
        ]);
        $this->hook->on('template:dashboard:show:before-filter-box', [
            'template' => 'Agents:dashboard/agent_projects',
            'callable' => function ($user = []) use ($container) {
                return ['agent_projects' => (new AgentAccess($container))->madeByAgentsOf((int) ($user['id'] ?? 0))];
            },
        ]);
        // Keep "All my projects" and agent-made projects in step on web requests (AgentAccess::syncWebRequest);
        // API calls go through AgentAccessMiddleware, which runs after core's API authentication.
        $this->on('app.bootstrap', function ($c) {
            (new AgentAccess($c))->syncWebRequest();
        });
        // Remember-me and other sign-ins happen after app.bootstrap but before authorization.
        $this->on('auth.success', function ($c) {
            (new AgentAccess($c))->syncAfterSignIn();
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
        $this->route->addRoute('agents/tokens', 'AgentTokenController', 'index', 'Agents');
        $this->route->addRoute('agents/tokens/create', 'AgentTokenController', 'create', 'Agents');
        $this->route->addRoute('agents/tokens/revoke/confirm', 'AgentTokenController', 'confirmRevoke', 'Agents');
        $this->route->addRoute('agents/tokens/revoke', 'AgentTokenController', 'revoke', 'Agents');
        $this->applicationAccessMap->add('AgentTokenController', ['index', 'create', 'confirmRevoke', 'revoke', 'provision'], Role::APP_USER);
        $this->applicationAccessMap->add('AgentTokenController', ['ownerAccess'], Role::APP_ADMIN);
        $this->route->addRoute('agents/tokens/provision', 'AgentTokenController', 'provision', 'Agents');
        $this->route->addRoute('agents/tokens/owner', 'AgentTokenController', 'ownerAccess', 'Agents');
        $this->route->addRoute('agents/project/add-all', 'AgentProjectController', 'addAll', 'Agents');
        $this->projectAccessMap->add('AgentProjectController', 'addAll', Role::PROJECT_MANAGER);
        $this->route->addRoute('wip',            'WipController',   'index',   'Agents');
        $this->route->addRoute('wip/fix',        'WipController',   'fix',     'Agents');

        // JSON-RPC: withObject so core wins any name clash (withCallback/withClassAndMethod would shadow core).
        $this->api->getProcedureHandler()->withObject(new AgentsRosterProcedure($this->container));
        $this->api->getProcedureHandler()->withObject(new AgentsWipProcedure($this->container));

        (new \Kanboard\Plugin\Agents\Subscriber\MoveProvenanceSubscriber($this->container))->register();
    }

    /** McpServer 0.7.0 asks this for each tool. The handlers check permissions again. */
    public function isMcpToolEnabled(string $tool): bool
    {
        return (new Model\McpProvisioning($this->container))->isToolEnabled($tool);
    }

    public function getMcpHandlers(): array
    {
        $mcp = new Model\McpProvisioning($this->container);
        return [
            'listAgents' => $mcp->roster(...),
            'createAgent' => $mcp->create(...),
            'disableAgent' => $mcp->disable(...),
            'wipMoveToDone' => $mcp->wipMoveToDone(...),
            'wipAssign' => $mcp->wipAssign(...),
        ];
    }

    public function getMcpTokenAccounts(): array
    {
        return array_column((new Model\AgentTokens($this->container))->accounts(), 'username', 'id');
    }

    /** McpServer 0.9.0 asks this on every call made with a machine key, and for the agents its Machines page offers. */
    public function getMachineKeyAccounts(int $ownerId, ?int $agentId = null): array
    {
        return (new Model\AgentTokens($this->container))->machineAccounts($ownerId, $agentId);
    }

    public function getPluginName(): string        { return 'Agents'; }
    public function getPluginDescription(): string { return t('Provision API-only agents, manage their MCP tokens with McpServer, and see their work in progress.'); }
    public function getPluginAuthor(): string      { return 'Carmelo Santana'; }
    public function getPluginVersion(): string     { return '0.12.0'; }
    public function getCompatibleVersion(): string { return '>=1.2.47'; }
}
