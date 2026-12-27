<?php
require_once 'tests/units/Base.php';

use KanboardTests\units\Base;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Plugin\Loader;
use Kanboard\Plugin\Agents\Controller\AgentController;
use Kanboard\Plugin\Agents\Controller\AgentTokenController;
use Kanboard\Plugin\Agents\Model\AgentTable;
use Kanboard\Plugin\McpServer\Auth\TokenStore;
use Kanboard\Plugin\McpServer\Plugin as McpServer;

class AgentTokenControllerTest extends Base
{
    private int $agent;
    private int $owner;
    private string $html = '';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../Schema/Sqlite.php';
        $pdo = $this->container['db']->getConnection();
        \Kanboard\Plugin\Agents\Schema\version_1($pdo);
        \Kanboard\Plugin\Agents\Schema\version_4($pdo);
        \Kanboard\Plugin\Agents\Schema\version_5($pdo);
        \Kanboard\Plugin\Agents\Schema\version_6($pdo);
        $users = $this->container['userModel'];
        $this->owner = $users->create(['username' => 'alice']);
        $this->agent = $users->create(['username' => 'alice.codex']);
        $disabled = $users->create(['username' => 'alice.claude', 'is_active' => 0]);
        $table = new AgentTable($this->container);
        $table->insert($this->owner, $this->agent, 'codex');
        $table->insert($this->owner, $disabled, 'claude');
        $_SESSION['user'] = $users->getById(1);
        $response = $this->createStub(Response::class);
        $response->method('html')->willReturnCallback(function ($html) { $this->html = $html; });
        $this->container['response'] = $response;
    }

    private function enableMcp(string $version = '0.7.0'): TokenStore
    {
        if (! class_exists(TokenStore::class)) {
            $this->markTestSkipped('Requires the optional McpServer 0.5.0 plugin.');
        }
        require_once PLUGINS_DIR.'/McpServer/Schema/Sqlite.php';
        \Kanboard\Plugin\McpServer\Schema\version_4($this->container['db']->getConnection());
        $loader = $this->createStub(Loader::class);
        $loader->method('getPlugins')->willReturn(['McpServer' => new class($this->container, $version) extends McpServer {
            public function __construct($container, private string $served) { parent::__construct($container); }
            public function getPluginVersion(): string { return $this->served; } // 0.7.0 is the first that serves our tools
        }]);
        $this->container['pluginLoader'] = $loader;
        return new TokenStore($this->container['db']);
    }

    public function testOnlyTheOwnerCanDelegateOneWriteCredentialAndStopIt(): void
    {
        $store = $this->enableMcp();
        $params = ['agent_user_id' => $this->agent, 'allow' => '1'];
        $one = $store->issue($this->agent, 'one', 'write', null)['id'];
        $two = $store->issue($this->agent, 'two', 'write', null)['id'];
        $request = $params + ['token_id' => $one];
        $this->post($params + ['role' => 'app-user', 'owner_user_id' => $this->owner])->ownerAccess();
        $this->assertForbidden(fn () => $this->post($request)->provision());
        $users = $this->container['userModel'];
        $_SESSION['user'] = $users->getById($this->owner);
        $this->assertForbidden(fn () => $this->request($request)->provision());
        $this->assertForbidden(fn () => $this->post($request + ['csrf_token' => 'bad'])->provision());
        foreach ([$store->issue($this->agent, 'read', 'read', null), $store->issue($this->owner, 'wrong', 'write', null)] as $bad) {
            $this->assertForbidden(fn () => $this->post($params + ['token_id' => $bad['id']])->provision());
        }
        $this->post($request)->provision();
        $plugin = new \Kanboard\Plugin\Agents\Plugin($this->container);
        $_SESSION['user'] = $users->getById($this->agent);
        $this->container['mcpServerTokenScope'] = 'write';
        $this->container['mcpServerTokenId'] = $two;
        self::assertFalse($plugin->isMcpToolEnabled('agent_create'));
        $this->container['mcpServerTokenId'] = $one;
        self::assertTrue($plugin->isMcpToolEnabled('agent_create'));
        $created = $plugin->getMcpHandlers()['createAgent'](['kind' => 'pi']);
        $user = $users->getById($created['agent_user_id']);
        self::assertSame('app-user', $user['role']);
        self::assertEmpty($user['api_access_token']);
        self::assertSame([], $store->forUser((int) $user['id']));
        $table = new AgentTable($this->container);
        $row = $table->getByAgent($user['id']);
        self::assertSame($this->owner, (int) $row['owner_user_id']);
        self::assertSame(0, (int) $row['all_projects']);
        self::assertSame(0, (int) $row['provision_token_id']);
        $users->disable($this->owner);
        self::assertFalse($plugin->isMcpToolEnabled('agent_create'));
    }

    public function testOnlyAdminsSeeLinksOnActiveRows(): void
    {
        $this->enableMcp();
        $controller = new AgentController($this->container);
        $controller->index();
        $this->assertSame(1, substr_count($this->html, '>MCP tokens</a>'));
        $this->assertMatchesRegularExpression('/AgentTokenController[^"]*agent_user_id='.$this->agent.'\b/', $this->html);
        $_SESSION['user'] = $this->container['userModel']->getById($this->owner);
        $controller->index();
        $this->assertStringNotContainsString('AgentTokenController', $this->html);
    }

    public function testNewAgentOwnerCanIssueRotateAndRevokeOnlyTheirOwn(): void
    {
        $store = $this->enableMcp();
        $users = $this->container['userModel'];
        $_SESSION['user'] = $users->getById($this->owner);
        $created = (new \Kanboard\Plugin\Agents\Model\AgentProvisioner($this->container))->create($this->owner, 'pi');
        $id = $created['agent_user_id'];
        self::assertSame([$id => $created['username']], (new \Kanboard\Plugin\Agents\Plugin($this->container))->getMcpTokenAccounts());
        $params = ['agent_user_id' => $id];
        $this->request($params)->index();
        $this->post($params + ['nonce' => $store->issueNonce($this->owner)] + $this->createForm($store))->create();
        $token = $store->forUser($id)[0];
        $this->request($params + ['replace_id' => $token['id']])->index();
        self::assertStringContainsString('Create replacement', $this->html);
        $params['token_id'] = $token['id'];
        $_SESSION['user'] = $users->getById($users->create(['username' => 'bob']));
        $this->assertForbidden(fn () => $this->request($params)->index());
        $this->assertForbidden(fn () => $this->post($params)->revoke());
        $_SESSION['user'] = $users->getById($this->owner);
        $this->post($params)->revoke();
        self::assertSame([], $store->forUser($id));
    }

    public function testAdminGrantIsBoundToCurrentOwnerAndAgentRole(): void
    {
        $this->enableMcp();
        $users = $this->container['userModel'];
        $params = ['agent_user_id' => $this->agent, 'owner_user_id' => $this->owner, 'role' => 'app-user', 'allow' => '1'];
        $this->request($params)->index();
        self::assertStringContainsString('Allow owner to manage tokens', $this->html);
        $this->assertForbidden(fn () => $this->request($params)->ownerAccess());
        $_SESSION['user'] = $users->getById($this->owner);
        $this->assertForbidden(fn () => $this->post($params)->ownerAccess());
        $_SESSION['user'] = $users->getById(1);
        $this->post($params)->ownerAccess();
        $_SESSION['user'] = $users->getById($this->owner);
        $this->request($params)->index();
        self::assertStringNotContainsString('ownerAccess', $this->html);
        $this->container['db']->table('users')->eq('id', $this->agent)->update(['role' => 'app-manager']);
        $this->assertForbidden(fn () => $this->request($params)->index());
        $_SESSION['user'] = $users->getById(1);
        $this->assertForbidden(fn () => $this->post($params)->ownerAccess());
        $params['role'] = 'app-manager';
        $this->post($params)->ownerAccess();
        $_SESSION['user'] = $users->getById($this->owner);
        $this->request($params)->index();
        $_SESSION['user'] = $users->getById(1);
        $params['allow'] = '0';
        $this->post($params)->ownerAccess();
        $_SESSION['user'] = $users->getById($this->owner);
        $this->assertForbidden(fn () => $this->request($params)->index());
        $_SESSION['user'] = $users->getById(1);
        $this->container['db']->table('users')->eq('id', $this->agent)->update(['role' => 'app-admin']);
        $this->assertForbidden(fn () => $this->request($params)->index());
    }

    public function testMachinesIsLinkedOnlyWhenMcpServerHasIt(): void
    {
        $this->enableMcp('0.8.0');
        (new AgentController($this->container))->index();
        $this->assertStringNotContainsString('MachineController', $this->html);
        $this->enableMcp('0.9.0');
        (new AgentController($this->container))->index();
        $this->assertMatchesRegularExpression('/MachineController[^"]*plugin=McpServer[^>]*>Machines<\/a>/', $this->html);
    }

    public function testRevokingATokenThatMayCreateAgentsWarnsFirst(): void
    {
        $store = $this->enableMcp();
        $creator = $store->issue($this->agent, 'creator', 'write', null)['id'];
        $other = $store->issue($this->agent, 'other', 'write', null)['id'];
        $this->container['db']->table('agents')->eq('agent_user_id', $this->agent)->update(['provision_token_id' => $creator]);
        $this->request(['agent_user_id' => $this->agent, 'token_id' => $other])->confirmRevoke();
        $this->assertStringNotContainsString('can create agents', $this->html);
        $this->request(['agent_user_id' => $this->agent, 'token_id' => $creator])->confirmRevoke();
        $this->assertStringContainsString('This token can create agents. A machine key cannot take that over.', $this->html);
    }

    public function testStandaloneInstallHasNoTokenLink(): void
    {
        (new AgentController($this->container))->index();
        $this->assertStringNotContainsString('AgentTokenController', $this->html);
    }

    private function request(array $query, array $post = [], string $method = 'GET'): AgentTokenController
    {
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => $method], $query, $post, [], []);
        return new AgentTokenController($this->container);
    }

    public function testAgentPageShowsOnlyThatAgentsMetadataAndFixedCreateForm(): void
    {
        $store = $this->enableMcp();
        $issued = $store->issue($this->agent, '<device>', 'write', null);
        $store->issue($this->owner, 'hidden client', 'read', null);
        $this->request(['agent_user_id' => $this->agent])->index();
        $this->assertStringContainsString('alice.codex', $this->html);
        $this->assertStringContainsString('&lt;device&gt;', $this->html);
        $this->assertStringContainsString('Read-write', $this->html);
        $this->assertStringContainsString('Last used', $this->html);
        $this->assertStringContainsString('Expires', $this->html);
        $this->assertStringNotContainsString('hidden client', $this->html);
        $this->assertFalse(str_contains($this->html, $issued['token']));
        $this->assertStringNotContainsString('token_hash', $this->html);
        $this->assertStringContainsString('type="hidden" name="agent_user_id" value="'.$this->agent.'"', $this->html);
        $this->assertMatchesRegularExpression('/name="nonce" value="[a-f0-9]{32}"/', $this->html);
        $this->assertStringContainsString('name="csrf_token"', $this->html);
        $this->assertStringContainsString('Create token', $this->html);
    }

    public function testStandaloneRouteIsForbidden(): void
    {
        $this->expectException(AccessForbiddenException::class);
        $this->request(['agent_user_id' => $this->agent])->index();
    }

    private function post(array $values): AgentTokenController
    {
        return $this->request([], $values + ['csrf_token' => $this->container['token']->getCSRFToken()], 'POST');
    }

    private function createForm(TokenStore $store): array
    {
        return [
            'agent_user_id' => $this->agent, 'nonce' => $store->issueNonce(1),
            'name' => 'office', 'scope' => 'read', 'expiry' => '7',
        ];
    }

    public function testCreateIssuesOneNamedTokenAndRejectsReplay(): void
    {
        $store = $this->enableMcp();
        $form = $this->createForm($store);
        $this->post($form)->create();
        $this->assertSame(1, preg_match('/id="mcp-token"[^>]*data-username="alice.codex"/', $this->html));
        $this->assertSame(1, preg_match_all('/kbmcp_[0-9]+_[a-f0-9]{64}/', $this->html, $matches));
        $this->assertNotNull($store->verify($this->agent, $matches[0][0]));
        $this->assertTrue(str_contains($this->html, 'Back to agent tokens'));
        $this->post($form)->create();
        $tokens = $store->forUser($this->agent);
        $this->assertCount(1, $tokens);
        $this->assertSame('office', $tokens[0]['name']);
        $this->assertSame('read', $tokens[0]['scope']);
        $this->assertEqualsWithDelta(time() + 7 * 86400, $tokens[0]['expires_at'], 3);
    }

    public function testRotatePresetsNameAndScopeAndKeepsOriginalWorking(): void
    {
        $store = $this->enableMcp();
        $old = $store->issue($this->agent, 'original', 'write', null);
        $this->request(['agent_user_id' => $this->agent, 'replace_id' => $old['id']])->index();
        $this->assertStringContainsString('Create replacement', $this->html);
        $this->assertStringContainsString('value="original"', $this->html);
        $this->assertMatchesRegularExpression('/<option [^>]*value="write"[^>]*selected/', $this->html);
        $this->assertStringContainsString('whoami', $this->html);
        $this->assertStringContainsString('>Rotate</a>', $this->html);
        $this->post(['replace_id' => $old['id'], 'scope' => 'write'] + $this->createForm($store))->create();
        $this->assertTrue(str_contains($this->html, 'kbmcp_'.$old['id'].'_…'));
        $this->assertCount(2, $store->forUser($this->agent));
        $this->assertNotNull($store->verify($this->agent, $old['token']));
    }

    public function testRevokeConfirmsTheNamedTokenAndOnlyRevokesThatOne(): void
    {
        $store = $this->enableMcp();
        $old = $store->issue($this->agent, '<old>', 'write', null);
        $new = $store->issue($this->agent, 'new', 'read', null);
        $params = ['agent_user_id' => $this->agent, 'token_id' => $old['id']];
        $this->request($params)->index();
        $this->assertStringContainsString('>Revoke</a>', $this->html);
        $this->request($params)->confirmRevoke();
        $this->assertStringContainsString('&lt;old&gt;', $this->html);
        $this->assertStringContainsString('alice.codex', $this->html);
        $this->assertStringContainsString('Revoke token', $this->html);
        $this->assertStringContainsString('name="csrf_token"', $this->html);
        $this->assertCount(2, $store->forUser($this->agent));
        $this->post($params)->revoke();
        $this->assertNull($store->verify($this->agent, $old['token']));
        $this->assertNotNull($store->verify($this->agent, $new['token']));
    }

    public function testCreatedAgentDistinguishesJsonRpcAndLinksAdminToMcp(): void
    {
        $this->enableMcp();
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'POST'], [], [
            'csrf_token' => $this->container['token']->getCSRFToken(), 'kind' => 'codex',
        ], [], []);
        (new AgentController($this->container))->create();
        $agent = (new AgentTable($this->container))->getByOwner(1)[0];
        $this->html = preg_replace('/[a-f0-9]{50,}/', '[redacted]', $this->html);
        $this->assertStringContainsString('JSON-RPC', $this->html);
        $this->assertStringNotContainsString('KANBOARD_API_KEY', $this->html);
        $this->assertStringNotContainsString('MCP environment', $this->html);
        $this->assertMatchesRegularExpression('/AgentTokenController[^"]*agent_user_id='.$agent['agent_user_id'].'\b[^>]*>MCP tokens<\/a>/', $this->html);
    }

    private function assertForbidden(callable $request): void
    {
        try {
            $request();
            self::fail('Expected access to be denied');
        } catch (AccessForbiddenException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testEveryActionChecksPrivilegesAndAgentStatusAtRequestTime(): void
    {
        $store = $this->enableMcp();
        $token = $store->issue($this->agent, 'existing', 'read', null);
        $form = $this->createForm($store) + ['token_id' => $token['id']];
        $denied = function (array $params) {
            $this->assertForbidden(fn () => $this->request($params)->index());
            $this->assertForbidden(fn () => $this->post($params)->create());
            $this->assertForbidden(fn () => $this->request($params)->confirmRevoke());
            $this->assertForbidden(fn () => $this->post($params)->revoke());
        };

        $denied(['agent_user_id' => $this->owner] + $form);
        $denied(['agent_user_id' => [$this->agent]] + $form);
        $users = $this->container['userModel'];
        $_SESSION['user'] = $users->getById($this->owner);
        $denied($form);
        $_SESSION['user'] = $users->getById(1);
        $users->disable($this->agent);
        $denied($form);
        $users->enable($this->agent);
        // Even if the admin session hasn't refreshed yet, the current role must permit the action.
        $this->container['db']->table('users')->eq('id', 1)->update(['role' => 'app-user']);
        $denied($form);
        $this->assertCount(1, $store->forUser($this->agent));
    }

    public function testMutationRequiresPostAndBodyCsrf(): void
    {
        $store = $this->enableMcp();
        $token = $store->issue($this->agent, 'existing', 'read', null);
        $form = $this->createForm($store) + ['token_id' => $token['id']];
        foreach (['create', 'revoke'] as $action) {
            $this->assertForbidden(fn () => $this->request($form)->$action());
            $this->assertForbidden(fn () => $this->request([], $form, 'POST')->$action());
            $this->assertForbidden(fn () => $this->post($form + ['csrf_token' => 'invalid'])->$action());
        }
        $this->assertCount(1, $store->forUser($this->agent));
    }

    public function testCannotRotateOrRevokeAnotherAccountsToken(): void
    {
        $store = $this->enableMcp();
        $token = $store->issue($this->owner, 'personal', 'read', null);
        $params = $this->createForm($store) + ['replace_id' => $token['id'], 'token_id' => $token['id']];
        $this->assertForbidden(fn () => $this->request($params)->index());
        $this->assertForbidden(fn () => $this->post($params)->create());
        $this->assertForbidden(fn () => $this->request($params)->confirmRevoke());
        $this->assertForbidden(fn () => $this->post($params)->revoke());
        $this->assertCount(0, $store->forUser($this->agent));
        $this->assertNotNull($store->verify($this->owner, $token['token']));
    }

    public function testRejectedReplacementLeavesOriginalIntact(): void
    {
        $store = $this->enableMcp();
        $token = $store->issue($this->agent, 'existing', 'read', null);
        $form = ['replace_id' => $token['id']];
        foreach ([['name' => ' '], ['scope' => 'other'], ['nonce' => 'invalid']] as $invalid) {
            $this->post($invalid + $form + $this->createForm($store))->create();
        }
        $this->assertForbidden(fn () => $this->post(['expiry' => '-1'] + $form + $this->createForm($store))->create());
        $this->assertCount(1, $store->forUser($this->agent));
        $this->assertNotNull($store->verify($this->agent, $token['token']));
    }
}
