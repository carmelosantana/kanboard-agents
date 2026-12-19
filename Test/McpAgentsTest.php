<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/WipFixture.php';

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Agents\Model\AgentTable;
use Kanboard\Plugin\Agents\Model\AgentTokens;
use Kanboard\Plugin\Agents\Plugin;
use KanboardTests\units\Base;

// The MCP handlers, called as McpServer calls them. No McpServer class is needed.
class McpAgentsTest extends Base
{
    use WipFixture;

    private const TOKEN = 41;

    private int $alice;
    private int $bob;
    private int $codex;
    private int $claude;
    private int $bobs;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        foreach ([1, 4, 5, 6] as $version) {
            ('Kanboard\Plugin\Agents\Schema\version_'.$version)($this->container['db']->getConnection());
        }
        $this->alice = $this->user('alice');
        $this->bob = $this->user('bob');
        $this->codex = $this->rosterAgent($this->alice, 'alice.codex', 'codex');
        $this->claude = $this->rosterAgent($this->alice, 'alice.claude', 'claude');
        $this->bobs = $this->rosterAgent($this->bob, 'bob.pi', 'pi');
        $this->actAs($this->alice);
    }

    private function rosterAgent(int $owner, string $username, string $kind): int
    {
        $id = $this->user($username);
        $this->assertTrue((new AgentTable($this->container))->insert($owner, $id, $kind, provisioned: true));
        return $id;
    }

    /** The owner's "Allow agent creation" click for one credential of an agent. */
    private function allowCreation(int $agent, int $token = self::TOKEN): void
    {
        $this->container['db']->table('agents')->eq('agent_user_id', $agent)->update(['provision_token_id' => $token]);
    }

    private function signIn(int $user, int $token = self::TOKEN, string $scope = 'write'): void
    {
        $this->actAs($user);
        $this->container['mcpServerTokenId'] = $token;
        $this->container['mcpServerTokenScope'] = $scope;
    }

    private function call(string $handler, array $args = []): array
    {
        return (new Plugin($this->container))->getMcpHandlers()[$handler]($args);
    }

    private function denied(string $handler, array $args = []): void
    {
        try {
            $this->call($handler, $args);
        } catch (AccessDeniedException $e) {
            $this->assertSame('', $e->getMessage(), 'every denial looks the same');
            return;
        }
        $this->fail("$handler was not denied");
    }

    private function invalid(string $handler, array $args): string
    {
        try {
            $this->call($handler, $args);
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage();
        }
        $this->fail("$handler accepted ".json_encode($args));
    }

    private function active(int $user): bool
    {
        return (int) $this->container['userModel']->getById($user)['is_active'] === 1;
    }

    private function names(array $result): array
    {
        return array_column($result['agents'], 'username');
    }

    // ── agent_roster ─────────────────────────────────────────────────────────

    // Catches: dropping the owner filter, oldest-first order, leaving disabled agents out.
    public function testAHumanListsOnlyTheirOwnAgentsNewestFirst(): void
    {
        $this->container['userModel']->disable($this->codex);
        $r = $this->call('listAgents');
        $this->assertSame(['alice.claude', 'alice.codex'], $this->names($r));
        $this->assertSame([true, false], array_column($r['agents'], 'is_active'));
        $this->assertSame(2, $r['total']);
        $this->assertNull($r['next_offset']);
        $this->assertFalse($r['can_create']);
        $this->assertStringStartsWith('http', $r['manage_url']);
        $this->assertStringContainsString('AgentController', $r['manage_url']);
        $this->assertSame(['agent_user_id', 'username', 'name', 'kind', 'is_active', 'created_at',
            'all_projects', 'all_projects_role', 'projects', 'made_projects'], array_keys($r['agents'][0]));
    }

    // Catches: giving an administrator every owner's agents here.
    public function testAnAdministratorAlsoListsOnlyTheirOwn(): void
    {
        $this->actAs(1);
        $this->assertSame([], $this->call('listAgents')['agents']);
        $this->rosterAgent(1, 'admin.codex', 'codex');
        $this->assertSame(['admin.codex'], $this->names($this->call('listAgents')));
    }

    // Catches: widening to the owner's roster without the grant, or for the agent instead of the token.
    public function testAnAgentSeesItselfUnlessItsCredentialMayCreateAgents(): void
    {
        $this->signIn($this->codex);
        $this->assertSame(['alice.codex'], $this->names($this->call('listAgents')));
        $this->allowCreation($this->codex);
        $r = $this->call('listAgents');
        $this->assertSame(['alice.claude', 'alice.codex'], $this->names($r));
        $this->assertTrue($r['can_create']);
        $this->signIn($this->codex, self::TOKEN + 1);
        $this->assertSame(['alice.codex'], $this->names($this->call('listAgents')));
        $this->signIn($this->codex, scope: 'read');
        $this->assertSame(['alice.codex'], $this->names($this->call('listAgents')));
    }

    // Catches: reading provision_token_id alone instead of the full owner() rule.
    public function testALostGrantNarrowsTheRosterAgain(): void
    {
        $users = $this->container['db']->table('users');
        $wide = fn () => count($this->call('listAgents')['agents']) === 2;
        $this->signIn($this->codex);

        $this->allowCreation($this->codex);
        $this->assertTrue($wide());
        $this->allowCreation($this->codex, 0);
        $this->assertFalse($wide());

        $this->allowCreation($this->codex);
        $this->container['userModel']->disable($this->alice);
        $this->assertFalse($wide());
        $this->container['userModel']->enable($this->alice);
        $this->assertTrue($wide());

        $users->eq('id', $this->codex)->update(['role' => Role::APP_MANAGER]);
        $this->assertFalse($wide());
    }

    // Catches: a missing sign-in check.
    public function testSignedOutCallersAreDenied(): void
    {
        $this->actAsAppToken();
        $this->denied('listAgents');
        $this->denied('createAgent', ['kind' => 'pi']);
        $this->denied('disableAgent', ['username' => 'alice.codex']);
        $this->denied('wipMoveToDone', ['task_id' => 1, 'expected_date_modification' => 0]);
        $this->denied('wipAssign', ['task_id' => 1, 'expected_date_modification' => 0, 'assignee_id' => $this->codex]);
    }

    // Catches: an unbounded limit, an off-by-one in next_offset, an ignored offset.
    public function testPagingIsBounded(): void
    {
        foreach ([['limit' => 0], ['limit' => 51], ['limit' => '5'], ['offset' => -1]] as $bad) {
            $this->invalid('listAgents', $bad);
        }
        $this->assertNull($this->call('listAgents', ['limit' => 50])['next_offset']);
        $one = $this->call('listAgents', ['limit' => 1]);
        $this->assertSame(['alice.claude'], $this->names($one));
        $this->assertSame(1, $one['next_offset']);
        $two = $this->call('listAgents', ['limit' => 1, 'offset' => 1]);
        $this->assertSame(['alice.codex'], $this->names($two));
        $this->assertNull($two['next_offset']);
        $this->assertSame(2, $two['total']);
    }

    // Catches: reconcileOwner() in the read, or any credential, email or project name in a row.
    public function testTheRosterReadWritesNothingAndLeaksNothing(): void
    {
        $secret = $this->project('Secret plan', [$this->alice => Role::PROJECT_MANAGER]);
        $this->container['db']->table('agents')->eq('agent_user_id', $this->codex)->update(['all_projects' => 1]);
        $this->container['db']->table('users')->eq('id', $this->codex)
            ->update(['api_access_token' => 'tok-api', 'token' => 'tok-feed', 'email' => 'hidden@example.org']);
        $this->container['projectUserRoleModel']->addUser($secret, $this->claude, Role::PROJECT_MEMBER);
        $dump = fn () => array_map(fn ($t) => $this->container['db']->table($t)->findAll(),
            ['agents', 'agent_project_grants', 'agent_made_projects', 'project_has_users', 'users']);
        $before = $dump();

        $r = $this->call('listAgents');

        $this->assertSame($before, $dump());
        $this->assertSame([1, 0], array_column($r['agents'], 'projects'));
        $this->assertSame([false, true], array_column($r['agents'], 'all_projects'));
        $json = json_encode($r);
        foreach (['Secret plan', 'tok-api', 'tok-feed', 'hidden@', 'password', 'token'] as $leak) {
            $this->assertStringNotContainsString($leak, $json);
        }
    }

    // ── agent_create ─────────────────────────────────────────────────────────

    // Catches: skipping the per-credential grant, for a person or for an agent.
    public function testCreateNeedsTheGrantOnThisCredential(): void
    {
        $this->denied('createAgent', ['kind' => 'pi']);
        $this->signIn($this->codex);
        $this->denied('createAgent', ['kind' => 'pi']);
        $this->allowCreation($this->codex);
        $this->signIn($this->codex, self::TOKEN + 1);
        $this->denied('createAgent', ['kind' => 'pi']);
        $this->signIn($this->codex);
        $r = $this->call('createAgent', ['kind' => 'pi', 'label' => ' QA ']);
        $this->assertSame(['agent_user_id', 'username', 'manage_url'], array_keys($r));
        $this->assertSame('alice.pi', $r['username']);
        $row = (new AgentTable($this->container))->getByAgent($r['agent_user_id']);
        $this->assertSame([$this->alice, 0, 0], [(int) $row['owner_user_id'], (int) $row['provision_token_id'], (int) $row['all_projects']]);
        $user = $this->container['userModel']->getById($r['agent_user_id']);
        $this->assertSame(['QA', Role::APP_USER], [$user['name'], $user['role']]);
        $this->assertEmpty($user['api_access_token']);
    }

    // Catches: dropping the harness check, the 100-byte bound or the control character check.
    public function testCreateRefusesBadInput(): void
    {
        $this->allowCreation($this->codex);
        $this->signIn($this->codex);
        foreach ([['kind' => 'nope'], ['kind' => 7], ['kind' => 'pi', 'label' => str_repeat('a', 101)],
            ['kind' => 'pi', 'label' => "a\nb"]] as $bad) {
            $this->invalid('createAgent', $bad);
        }
        $this->call('createAgent', ['kind' => 'pi', 'label' => str_repeat('a', 100)]);
    }

    // Catches: no cap, an off-by-one, counting disabled agents, counting other owners' agents.
    public function testCreateStopsAtFiftyActiveAgents(): void
    {
        for ($n = 2; $n < 50; $n++) {
            $this->rosterAgent($this->alice, "alice.bulk$n", 'codex');
        }
        $this->allowCreation($this->codex);
        $this->signIn($this->codex);
        $this->assertStringContainsString('50', $this->invalid('createAgent', ['kind' => 'pi']));
        $this->container['userModel']->disable($this->claude);
        $this->assertSame('alice.pi', $this->call('createAgent', ['kind' => 'pi'])['username']);
        $this->invalid('createAgent', ['kind' => 'pi']);
    }

    // ── agent_disable ────────────────────────────────────────────────────────

    // Catches: not disabling, refusing a repeat, leaving private projects open.
    public function testTheOwnerDisablesOneAgentAndMayRepeatIt(): void
    {
        $private = (int) $this->container['projectModel']->create(['name' => 'Private', 'is_private' => 1], $this->codex);
        $r = $this->call('disableAgent', ['username' => 'alice.codex']);
        $this->assertSame([$this->codex, 'alice.codex', false, false],
            [$r['agent_user_id'], $r['username'], $r['is_active'], $r['already_disabled']]);
        $this->assertStringContainsString('not revoked', $r['note']);
        $this->assertFalse($this->active($this->codex));
        $this->assertTrue($this->active($this->claude));
        $this->assertSame(0, (int) $this->container['projectModel']->getById($private)['is_active']);
        $this->assertTrue($this->call('disableAgent', ['username' => 'alice.codex'])['already_disabled']);
    }

    // Catches: looking up by username without the owner check, or a message that tells them apart.
    public function testTheOwnerCannotDisableAnyoneElse(): void
    {
        foreach (['bob.pi', 'bob', 'alice', 'admin', 'nobody', ''] as $username) {
            $this->denied('disableAgent', ['username' => $username]);
        }
        $this->actAs(1);
        $this->denied('disableAgent', ['username' => 'alice.codex']);
        foreach ([$this->bobs, $this->bob, $this->alice, $this->codex, 1] as $user) {
            $this->assertTrue($this->active($user));
        }
    }

    // Catches: accepting an agent's credential, with or without the creation grant.
    public function testAgentsCannotDisableThemselvesOrSiblings(): void
    {
        $this->signIn($this->codex);
        foreach ([0, self::TOKEN] as $grant) {
            $this->allowCreation($this->codex, $grant);
            $this->denied('disableAgent', ['username' => 'alice.codex']);
            $this->denied('disableAgent', ['username' => 'alice.claude']);
        }
        // Even an agent that owns a roster row of its own, from before owners were checked.
        $this->rosterAgent($this->codex, 'alice.codex.pi', 'pi');
        $this->denied('disableAgent', ['username' => 'alice.codex.pi']);
        $this->assertTrue($this->active($this->codex) && $this->active($this->claude));
    }

    // ── per-tool visibility ──────────────────────────────────────────────────

    // Catches: listing agent_create without the grant, or agent_disable for an agent or a person with none.
    public function testToolsAreListedOnlyForCredentialsThatCanUseThem(): void
    {
        $visible = fn () => array_values(array_filter(['agent_roster', 'agent_create', 'agent_disable', 'wip_fix'],
            (new Plugin($this->container))->isMcpToolEnabled(...)));
        $this->assertFalse(method_exists(Plugin::class, 'isMcpProviderEnabled'), 'it would hide every tool');
        $this->assertSame(['agent_roster', 'agent_disable', 'wip_fix'], $visible());
        $this->signIn($this->codex);
        $this->assertSame(['agent_roster', 'wip_fix'], $visible());
        $this->allowCreation($this->codex);
        $this->assertSame(['agent_roster', 'agent_create', 'wip_fix'], $visible());
        $this->actAs($this->user('carol'));
        $this->assertSame(['agent_roster', 'wip_fix'], $visible());
    }

    // ── wip_fix ──────────────────────────────────────────────────────────────

    private function flagged(int $pid, int $owner): array
    {
        $t = $this->task($pid, 'In progress', $owner);
        $this->touch($t, ['is_active' => 0, 'date_completed' => time() - 86400]);
        return $this->ticket($t);
    }

    private function ticket(int $tid): array
    {
        return ['task_id' => $tid, 'expected_date_modification' => (int) $this->container['taskFinderModel']->getById($tid)['date_modification']];
    }

    private function board(array $members = []): int
    {
        return $this->project('P', $members + [$this->alice => Role::PROJECT_MEMBER, $this->codex => Role::PROJECT_MEMBER]);
    }

    // Catches: swapping the two actions, or dropping assignee_id.
    public function testBothFixesReachTheService(): void
    {
        $pid = $this->board();
        $args = $this->flagged($pid, $this->alice);
        $r = $this->call('wipMoveToDone', $args);
        $this->assertSame([true, $args['task_id'], 'move_to_done'], [$r['ok'], $r['task_id'], $r['action']]);
        $this->assertSame($this->col($pid, 'Done'), (int) $this->container['taskFinderModel']->getById($args['task_id'])['column_id']);
        $this->assertSame($this->alice, (int) $this->container['commentModel']->getById($r['comment_id'])['user_id']);

        $open = $this->task($pid, 'In progress');
        $r = $this->call('wipAssign', $this->ticket($open) + ['assignee_id' => $this->codex]);
        $this->assertSame([true, 'assign'], [$r['ok'], $r['action']]);
        $this->assertSame($this->codex, (int) $this->container['taskFinderModel']->getById($open)['owner_id']);
    }

    // Catches: turning an ordinary refusal into an error, or losing its reason.
    public function testRefusalsComeBackAsReasons(): void
    {
        $pid = $this->board();
        $reason = fn (string $handler, array $args) => $this->call($handler, $args) === ['ok' => false, 'reason' => $args['want']] ? $args['want'] : null;
        $moved = $this->flagged($pid, $this->alice);
        $this->assertSame('changed', $reason('wipMoveToDone', ['expected_date_modification' => 1, 'want' => 'changed'] + $moved));
        $this->assertSame('not_flagged', $reason('wipMoveToDone', ['want' => 'not_flagged'] + $this->ticket($this->task($pid, 'Ready', $this->alice))));
        $held = $this->flagged($pid, $this->alice);
        $this->tags($pid, $held['task_id'], ['hold']);
        $this->assertSame('hold', $reason('wipMoveToDone', ['want' => 'hold'] + $this->ticket($held['task_id'])));
        $free = $this->ticket($this->task($pid, 'In progress'));
        $this->assertSame('invalid_assignee', $reason('wipAssign', ['assignee_id' => $this->bob, 'want' => 'invalid_assignee'] + $free));
        $this->container['columnModel']->update($this->col($pid, 'Done'), 'Shipped');
        $subs = $this->task($pid, 'In progress', $this->alice);
        $this->subtask($subs, 'a', 2);
        $this->assertSame('no_done_column', $reason('wipMoveToDone', ['want' => 'no_done_column'] + $this->ticket($subs)));
    }

    // Catches: passing `forbidden` through as a result, for each caller below the required role.
    public function testForbiddenFixesAreDenied(): void
    {
        $pid = $this->board([$this->bob => Role::PROJECT_MEMBER]);
        $mine = $this->flagged($pid, $this->alice);
        $foreign = $this->flagged($this->project('Hidden', [$this->bob => Role::PROJECT_MEMBER]), $this->alice);
        $this->denied('wipMoveToDone', $foreign); // not a member
        $this->denied('wipMoveToDone', ['task_id' => 2147483647] + $foreign); // unknown ids answer like foreign ones
        $this->actAs($this->bob);
        $this->denied('wipMoveToDone', $mine); // someone else's ticket
        $this->signIn($this->codex);
        $this->denied('wipMoveToDone', $mine); // an agent on a person's ticket
        $this->actAs($this->alice);
        $this->container['projectUserRoleModel']->changeUserRole($pid, $this->alice, Role::PROJECT_VIEWER);
        $this->denied('wipMoveToDone', $mine); // a viewer
        $this->denied('wipAssign', $this->ticket($this->task($pid, 'In progress')) + ['assignee_id' => $this->codex]);
        $this->assertSame([], $this->container['commentModel']->getAll($mine['task_id']));
    }
}
