<?php
require_once 'tests/units/Base.php';
use KanboardTests\units\Base;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Agents\Controller\AgentController;
use Kanboard\Plugin\Agents\Api\AgentAccessMiddleware;
use Kanboard\Plugin\Agents\Model\AgentAccess;
use Kanboard\Plugin\Agents\Model\AgentTable;

class AgentAccessTest extends Base
{
    private int $owner;
    private int $agent;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../Schema/Sqlite.php';
        $pdo = $this->container['db']->getConnection();
        \Kanboard\Plugin\Agents\Schema\version_1($pdo);
        \Kanboard\Plugin\Agents\Schema\version_4($pdo);
        \Kanboard\Plugin\Agents\Schema\version_5($pdo);
        $this->owner = $this->user('carmelo');
        $this->agent = $this->user('carmelo.claude');
        (new AgentTable($this->container))->insert($this->owner, $this->agent, 'claude');
    }

    private function user(string $name): int
    {
        return (int) $this->container['userModel']->create(['username' => $name, 'password' => 'x1234567', 'role' => Role::APP_USER]);
    }

    private function project(string $name, int $ownerRoleFor = 0, string $role = Role::PROJECT_MANAGER, int $ownerId = 0, int $private = 0): int
    {
        $id = (int) $this->container['projectModel']->create(['name' => $name, 'is_private' => $private], $ownerId);
        if ($ownerRoleFor) {
            $this->container['projectUserRoleModel']->addUser($id, $ownerRoleFor, $role);
        }
        return $id;
    }

    private function role(int $projectId, int $userId): string
    {
        return $this->container['projectUserRoleModel']->getUserRole($projectId, $userId);
    }

    private function access(): AgentAccess
    {
        return new AgentAccess($this->container);
    }

    public function testAllProjectsGivesTheAgentEveryOwnerProjectWithTheChosenRole(): void
    {
        $a = $this->project('A', $this->owner);
        $b = $this->project('B', $this->owner, Role::PROJECT_MANAGER, 0, 1); // private projects count too
        $other = $this->project('Not mine');

        $summary = $this->access()->set($this->agent, true, Role::PROJECT_MEMBER);

        $this->assertSame(Role::PROJECT_MEMBER, $this->role($a, $this->agent));
        $this->assertSame(Role::PROJECT_MEMBER, $this->role($b, $this->agent));
        $this->assertSame('', $this->role($other, $this->agent));
        $this->assertTrue($summary['all']);
        $this->assertSame(2, $summary['projects']);
    }

    public function testTheAgentNeverOutranksItsOwner(): void
    {
        $viewer = $this->project('Read only', $this->owner, Role::PROJECT_VIEWER);
        $member = $this->project('Member', $this->owner, Role::PROJECT_MEMBER);

        $this->access()->set($this->agent, true, Role::PROJECT_MANAGER);

        $this->assertSame(Role::PROJECT_VIEWER, $this->role($viewer, $this->agent));
        $this->assertSame(Role::PROJECT_MEMBER, $this->role($member, $this->agent));
    }

    public function testOwnerProjectsReachedThroughAGroupCount(): void
    {
        $p = $this->project('Team board');
        $g = (int) $this->container['groupModel']->create('Team');
        $this->container['groupMemberModel']->addUser($g, $this->owner);
        $this->container['projectGroupRoleModel']->addGroup($p, $g, Role::PROJECT_MEMBER);

        $this->access()->set($this->agent, true, Role::PROJECT_MANAGER);

        $this->assertSame(Role::PROJECT_MEMBER, $this->role($p, $this->agent));
    }

    public function testTurningItOffRemovesOnlyWhatTheSwitchGranted(): void
    {
        $granted = $this->project('Granted', $this->owner);
        $manual = $this->project('Shared by hand', $this->owner);
        $this->container['projectUserRoleModel']->addUser($manual, $this->agent, Role::PROJECT_VIEWER);

        $this->access()->set($this->agent, true, Role::PROJECT_MEMBER);
        $this->assertSame(Role::PROJECT_VIEWER, $this->role($manual, $this->agent), 'a hand-made share is left alone');

        $summary = $this->access()->set($this->agent, false, Role::PROJECT_MEMBER);

        $this->assertSame('', $this->role($granted, $this->agent));
        $this->assertSame(Role::PROJECT_VIEWER, $this->role($manual, $this->agent));
        $this->assertFalse($summary['all']);
        $this->assertSame(1, $summary['projects']);
    }

    public function testChangingTheRoleUpdatesGrantedProjects(): void
    {
        $p = $this->project('A', $this->owner);
        $this->access()->set($this->agent, true, Role::PROJECT_MEMBER);

        $this->access()->set($this->agent, true, Role::PROJECT_VIEWER);

        $this->assertSame(Role::PROJECT_VIEWER, $this->role($p, $this->agent));
    }

    public function testARoleChangedByHandIsNoLongerManagedByTheSwitch(): void
    {
        $p = $this->project('A', $this->owner);
        $this->access()->set($this->agent, true, Role::PROJECT_MEMBER);
        $this->container['projectUserRoleModel']->changeUserRole($p, $this->agent, Role::PROJECT_VIEWER);

        $this->access()->set($this->agent, false, Role::PROJECT_MEMBER);

        $this->assertSame(Role::PROJECT_VIEWER, $this->role($p, $this->agent));
    }

    public function testNewOwnerProjectsAndLostOnesFollowOnReconcile(): void
    {
        $kept = $this->project('Kept', $this->owner);
        $lost = $this->project('Lost', $this->owner);
        $this->access()->set($this->agent, true, Role::PROJECT_MEMBER);

        $new = $this->project('New', $this->owner);
        $this->container['projectUserRoleModel']->removeUser($lost, $this->owner);
        $this->access()->reconcileOwner($this->owner);

        $this->assertSame(Role::PROJECT_MEMBER, $this->role($kept, $this->agent));
        $this->assertSame(Role::PROJECT_MEMBER, $this->role($new, $this->agent));
        $this->assertSame('', $this->role($lost, $this->agent));
    }

    public function testADisabledAgentLosesItsGrants(): void
    {
        $p = $this->project('A', $this->owner);
        $this->access()->set($this->agent, true, Role::PROJECT_MEMBER);
        $this->container['userModel']->disable($this->agent);

        $this->access()->reconcileAgent($this->agent);

        $this->assertSame('', $this->role($p, $this->agent));
    }

    public function testRejectsUnknownRolesAndNonAgents(): void
    {
        $this->assertNull($this->access()->set($this->agent, true, Role::APP_ADMIN));
        $this->assertNull($this->access()->set($this->owner, true, Role::PROJECT_MEMBER));
    }

    /** A project the agent creates through the API, recorded as the middleware does after the call. */
    private function made(string $name, int $private = 0, int $agent = 0): int
    {
        $agent = $agent ?: $this->agent;
        $before = $this->access()->lastProjectId();
        $id = (int) $this->container['projectModel']->create(['name' => $name, 'is_private' => $private], $agent, true);
        $this->access()->recordCreated($agent, $before);
        return $id;
    }

    public function testTheOwnerGetsManagerOnProjectsTheAgentMakes(): void
    {
        $made = $this->made('Agent board', 1);
        $viewerHere = $this->made('Agent board 2');
        $this->container['projectUserRoleModel']->addUser($viewerHere, $this->owner, Role::PROJECT_VIEWER);

        $this->assertSame(1, $this->access()->ensureOwnerOnAgentProjects($this->agent));

        $this->assertSame(Role::PROJECT_MANAGER, $this->role($made, $this->owner));
        $this->assertSame(Role::PROJECT_VIEWER, $this->role($viewerHere, $this->owner), 'an existing role is kept');
    }

    public function testRemovingTheOwnerFromAnAgentMadeProjectSticks(): void
    {
        $made = $this->made('Handed over');
        $this->access()->ensureOwnerOnAgentProjects($this->agent);
        $this->container['projectUserRoleModel']->removeUser($made, $this->owner);

        $this->access()->reconcileOwner($this->owner);

        $this->assertSame('', $this->role($made, $this->owner));
    }

    public function testSettingOwnerIdToTheAgentDoesNotMakeItAgentMade(): void
    {
        // A third party's project the agent manages: pointing owner_id at the agent must not pull the owner in.
        $theirs = $this->project('Someone else', $this->agent, Role::PROJECT_MANAGER);
        $before = $this->access()->lastProjectId();
        $this->container['projectModel']->update(['id' => $theirs, 'owner_id' => $this->agent]);
        $this->access()->recordCreated($this->agent, $before);

        $this->assertSame(0, $this->access()->ensureOwnerOnAgentProjects($this->agent));
        $this->assertSame('', $this->role($theirs, $this->owner));
        $this->assertSame([], $this->access()->madeByAgentsOf($this->owner));
    }

    public function testAProjectCreatedForTheAgentBySomeoneElseIsNotAgentMade(): void
    {
        // createProject(owner_id = agent) by another user still lands above $before, but the agent made nothing.
        $before = $this->access()->lastProjectId();
        $this->container['projectModel']->create(['name' => 'Gifted'], $this->agent, false);

        $this->assertSame(0, $this->access()->recordCreated($this->agent, $before));
    }

    public function testADisabledOwnerTakesTheAgentsGrantsAndMadeProjectsWithThem(): void
    {
        $p = $this->project('A', $this->owner);
        $this->access()->set($this->agent, true, Role::PROJECT_MEMBER);
        $this->container['userModel']->disable($this->owner);

        $this->access()->reconcileAgent($this->agent);
        $made = $this->made('After disable');

        $this->assertSame('', $this->role($p, $this->agent));
        $this->assertSame(0, $this->access()->ensureOwnerOnAgentProjects($this->agent));
        $this->assertSame('', $this->role($made, $this->owner));
    }

    public function testAFailedWriteRollsTheWholePassBack(): void
    {
        $a = $this->project('A', $this->owner);
        $b = $this->project('B', $this->owner);
        $this->container['db']->getConnection()->exec(
            "CREATE TRIGGER no_second_grant BEFORE INSERT ON agent_project_grants WHEN NEW.project_id = $b
             BEGIN SELECT RAISE(ABORT, 'refused'); END"
        );

        try {
            $this->access()->set($this->agent, true, Role::PROJECT_MEMBER);
            $this->fail('a failed write must throw');
        } catch (\RuntimeException $e) {
        }

        $this->assertSame('', $this->role($a, $this->agent), 'no untracked role left behind');
        $this->assertSame('', $this->role($b, $this->agent));
        $this->assertFalse($this->access()->summary($this->agent)['all'], 'the switch itself rolled back');
    }

    public function testDeletingAProjectDropsItsGrantAndRecord(): void
    {
        $p = $this->project('A', $this->owner);
        $made = $this->made('Made');
        $this->access()->set($this->agent, true, Role::PROJECT_MEMBER);

        $this->container['projectModel']->remove($p);
        $this->container['projectModel']->remove($made);

        $db = $this->container['db'];
        $this->assertSame(0, $db->table(AgentAccess::GRANTS)->count());
        $this->assertSame(0, $db->table(AgentAccess::MADE)->count());
    }

    public function testMadeByAgentsListsOnlyThisOwnersReachableAgentProjects(): void
    {
        $mine = $this->made('Agent board');
        $otherOwner = $this->user('someone');
        $otherAgent = $this->user('someone.codex');
        (new AgentTable($this->container))->insert($otherOwner, $otherAgent, 'codex');
        $this->made('Their board', 0, $otherAgent);
        $this->project('Human board', $this->owner, Role::PROJECT_MANAGER, $this->owner);

        $this->assertSame([], $this->access()->madeByAgentsOf($this->owner), 'not listed before the owner can reach it');
        $this->access()->ensureOwnerOnAgentProjects($this->agent);
        $rows = $this->access()->madeByAgentsOf($this->owner);

        $this->assertSame([$mine], array_map(fn ($r) => (int) $r['id'], $rows));
        $this->assertSame('carmelo.claude', $rows[0]['agent_username']);
        $this->assertSame(1, $this->access()->summary($this->agent)['made']);
    }

    public function testAWebSignedInAgentOfADisabledOwnerLosesItsGrantsOnItsNextRequest(): void
    {
        $p = $this->project('A', $this->owner);
        $this->access()->set($this->agent, true, Role::PROJECT_MEMBER);
        $this->container['userModel']->disable($this->owner);
        $_SESSION['user'] = $this->container['userModel']->getById($this->agent);
        session_set('agents_access_sync', time()); // the owner throttle must not apply to agents

        $this->access()->syncWebRequest();

        $this->assertSame('', $this->role($p, $this->agent));
        $this->assertTrue($this->container['userSession']->isLogged());
    }

    public function testAWebSignedInAgentIsSignedOutWhenTheSyncFails(): void
    {
        $this->access()->set($this->agent, true, Role::PROJECT_MEMBER);
        $this->container['db']->getConnection()->exec('DROP TABLE agent_project_grants');
        $_SESSION['user'] = $this->container['userModel']->getById($this->agent);

        try {
            $this->access()->syncWebRequest();
            $this->fail('the request must be refused');
        } catch (AccessForbiddenException $e) {
        }

        $this->assertFalse($this->container['userSession']->isLogged());
    }

    public function testASignInDuringTheRequestSyncsTheAgentBeforeAuthorization(): void
    {
        // Remember-me signs in after app.bootstrap; auth.success must still sync.
        $p = $this->project('A', $this->owner);
        $this->access()->set($this->agent, true, Role::PROJECT_MEMBER);
        $this->container['userModel']->disable($this->owner);
        $this->container->register(new \Kanboard\ServiceProvider\ApiProvider());
        (new \Kanboard\Plugin\Agents\Plugin($this->container))->initialize();
        $_SESSION['user'] = $this->container['userModel']->getById($this->agent);

        $this->container['dispatcher']->dispatch(new \Kanboard\Event\AuthSuccessEvent('RememberMe'), 'auth.success');

        $this->assertSame('', $this->role($p, $this->agent));
    }

    /** @dataProvider tokenRoutes */
    #[\PHPUnit\Framework\Attributes\DataProvider('tokenRoutes')]
    public function testAUserTokenRouteSyncsTheTokensAgentEvenWithAnotherSession(string $controller, bool $bystanderSession): void
    {
        $p = $this->project('A', $this->owner);
        $this->access()->set($this->agent, true, Role::PROJECT_MEMBER);
        $this->container['userModel']->disable($this->owner);
        $this->container['db']->table('users')->eq('id', $this->agent)->update(['token' => 'feedtoken123']);
        if ($bystanderSession) {
            $_SESSION['user'] = $this->container['userModel']->getById($this->user('bystander'));
        } else {
            unset($_SESSION['user']);
        }
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET'],
            ['controller' => $controller, 'action' => 'user', 'token' => 'feedtoken123'], [], [], []);
        $this->container['router']->dispatch();

        $this->access()->syncWebRequest();

        $this->assertSame('', $this->role($p, $this->agent));
    }

    public static function tokenRoutes(): array
    {
        return [
            'rss, no session'        => ['FeedController', false],
            'rss, bystander session' => ['FeedController', true],
            'ics, no session'        => ['ICalendarController', false],
            'ics, bystander session' => ['ICalendarController', true],
        ];
    }

    public function testApiMiddlewareRefusesTheCallWhenTheSyncFails(): void
    {
        $this->access()->set($this->agent, true, Role::PROJECT_MEMBER);
        $this->container['db']->getConnection()->exec('DROP TABLE agent_project_grants');
        $_SESSION['user'] = $this->container['userModel']->getById($this->agent);
        $m = new AgentAccessMiddleware($this->container);
        $m->defer = function (callable $fn) {};

        $this->expectException(\JsonRPC\Exception\AccessDeniedException::class);
        $m->execute('carmelo.claude', 'token', 'getMyProjects');
    }

    public function testTheTitleIconShowsOnlyToTheOwnerAndAdmins(): void
    {
        $made = $this->made('Agent board');
        $this->container->register(new \Kanboard\ServiceProvider\ApiProvider());
        (new \Kanboard\Plugin\Agents\Plugin($this->container))->initialize();
        $render = function (int $userId) use ($made) {
            $_SESSION['user'] = $this->container['userModel']->getById($userId);
            return $this->container['helper']->hook->render('template:dashboard:project:before-title', ['project' => ['id' => $made]]);
        };

        $this->assertStringContainsString('Made by carmelo.claude', $render($this->owner));
        $this->assertStringContainsString('Made by carmelo.claude', $render(1));
        $this->assertStringNotContainsString('agents-made', $render($this->user('bystander')));
    }

    public function testApiMiddlewareSyncsAnAgentNowAndItsProjectsAfterTheCall(): void
    {
        $p = $this->project('A', $this->owner);
        $this->access()->set($this->agent, true, Role::PROJECT_MEMBER);
        $this->container['projectUserRoleModel']->removeUser($p, $this->agent);
        $_SESSION['user'] = $this->container['userModel']->getById($this->agent);
        $deferred = [];

        $m = new AgentAccessMiddleware($this->container);
        $m->defer = function (callable $fn) use (&$deferred) { $deferred[] = $fn; };
        $m->execute('carmelo.claude', 'token', 'createProject');

        $this->assertSame(Role::PROJECT_MEMBER, $this->role($p, $this->agent), 'synced before the procedure runs');
        $made = (int) $this->container['projectModel']->create(['name' => 'Made by API'], $this->agent, true);
        $this->assertCount(1, $deferred);
        $deferred[0]();
        $this->assertSame(Role::PROJECT_MANAGER, $this->role($made, $this->owner), 'owner has it right after the call');
    }

    public function testApiMiddlewareSyncsAnOwnerAfterTheCall(): void
    {
        $this->access()->set($this->agent, true, Role::PROJECT_MEMBER);
        $_SESSION['user'] = $this->container['userModel']->getById($this->owner);
        $deferred = [];

        $m = new AgentAccessMiddleware($this->container);
        $m->defer = function (callable $fn) use (&$deferred) { $deferred[] = $fn; };
        $m->execute('carmelo', 'token', 'createProject');
        $p = $this->project('Owner made', $this->owner);
        $deferred[0]();

        $this->assertSame(Role::PROJECT_MEMBER, $this->role($p, $this->agent));
    }

    public function testApiMiddlewareIgnoresOtherUsers(): void
    {
        $_SESSION['user'] = $this->container['userModel']->getById($this->user('bystander'));
        $deferred = [];
        $m = new AgentAccessMiddleware($this->container);
        $m->defer = function (callable $fn) use (&$deferred) { $deferred[] = $fn; };

        $m->execute('bystander', 'token', 'getMe');

        $this->assertSame([], $deferred);
    }

    private function postAs(int $userId, array $post): void
    {
        $_SESSION['user'] = $this->container['userModel']->getById($userId);
        $this->container['response'] = $this->createMock(Response::class);
        $post['csrf_token'] = $this->container['token']->getCSRFToken();
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'POST'], [], $post, [], []);
    }

    public function testControllerSwitchesAllProjectsOnForTheOwner(): void
    {
        $p = $this->project('A', $this->owner);
        $this->postAs($this->owner, ['agent_user_id' => $this->agent, 'all_projects' => '1', 'role' => Role::PROJECT_MANAGER]);
        $this->container['response']->expects($this->once())->method('redirect')->with($this->stringContains('AgentController'));

        (new AgentController($this->container))->access();

        $this->assertSame(Role::PROJECT_MANAGER, $this->role($p, $this->agent));
        $this->assertSame('carmelo.claude now has all your projects as Manager (1 projects).', session_get('flash')['success'] ?? null);
    }

    public function testControllerTreatsAMissingCheckboxAsOff(): void
    {
        $p = $this->project('A', $this->owner);
        $this->access()->set($this->agent, true, Role::PROJECT_MEMBER);
        $this->postAs($this->owner, ['agent_user_id' => $this->agent, 'role' => Role::PROJECT_MEMBER]);

        (new AgentController($this->container))->access();

        $this->assertSame('', $this->role($p, $this->agent));
    }

    public function testControllerRefusesSomeoneElsesAgent(): void
    {
        $this->postAs($this->user('stranger'), ['agent_user_id' => $this->agent, 'all_projects' => '1', 'role' => Role::PROJECT_MEMBER]);

        $this->expectException(AccessForbiddenException::class);
        (new AgentController($this->container))->access();
    }

    public function testRowShowsTheSwitchAndDescribesTheAccess(): void
    {
        $this->project('A', $this->owner);
        $this->access()->set($this->agent, true, Role::PROJECT_MEMBER);

        $html = $this->container['template']->render('Agents:agent/access', [
            'agent_user_id' => $this->agent, 'is_active' => true, 'summary' => $this->access()->summary($this->agent),
        ]);

        $this->assertMatchesRegularExpression('/<input type="checkbox" role="switch" name="all_projects" value="1" id="agents-all-\d+"\s+checked/', $html);
        $this->assertMatchesRegularExpression('/<option value="project-member"\s+selected>Member<\/option>/', $html);
        $this->assertStringContainsString('Every project you are on, as Member', $html);
        $this->assertStringContainsString('1 project.', $html);
    }

    public function testDashboardSectionListsAgentMadeProjects(): void
    {
        $this->made('Agent board');
        $this->access()->ensureOwnerOnAgentProjects($this->agent);

        $html = $this->container['template']->render('Agents:dashboard/agent_projects', [
            'agent_projects' => $this->access()->madeByAgentsOf($this->owner),
        ]);

        $this->assertStringContainsString('Made by your agents', $html);
        $this->assertStringContainsString('Agent board', $html);
        $this->assertStringContainsString('carmelo.claude', $html);
        $this->assertSame('', trim($this->container['template']->render('Agents:dashboard/agent_projects', ['agent_projects' => []])));
    }
}
