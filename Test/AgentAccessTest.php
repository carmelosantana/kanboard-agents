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

    public function testTheOwnerGetsManagerOnProjectsTheAgentMakes(): void
    {
        $made = $this->project('Agent board', $this->agent, Role::PROJECT_MANAGER, $this->agent, 1);
        $viewerHere = $this->project('Agent board 2', $this->agent, Role::PROJECT_MANAGER, $this->agent);
        $this->container['projectUserRoleModel']->addUser($viewerHere, $this->owner, Role::PROJECT_VIEWER);

        $this->assertSame(1, $this->access()->ensureOwnerOnAgentProjects($this->agent));

        $this->assertSame(Role::PROJECT_MANAGER, $this->role($made, $this->owner));
        $this->assertSame(Role::PROJECT_VIEWER, $this->role($viewerHere, $this->owner), 'an existing role is kept');
    }

    public function testMadeByAgentsListsOnlyThisOwnersAgentProjects(): void
    {
        $mine = $this->project('Agent board', $this->agent, Role::PROJECT_MANAGER, $this->agent);
        $otherOwner = $this->user('someone');
        $otherAgent = $this->user('someone.codex');
        (new AgentTable($this->container))->insert($otherOwner, $otherAgent, 'codex');
        $this->project('Their board', $otherAgent, Role::PROJECT_MANAGER, $otherAgent);
        $this->project('Human board', $this->owner, Role::PROJECT_MANAGER, $this->owner);

        $rows = $this->access()->madeByAgentsOf($this->owner);

        $this->assertSame([$mine], array_map(fn ($r) => (int) $r['id'], $rows));
        $this->assertSame('carmelo.claude', $rows[0]['agent_username']);
        $this->assertSame(1, $this->access()->summary($this->agent)['made']);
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
        $made = $this->project('Made by API', $this->agent, Role::PROJECT_MANAGER, $this->agent);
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
        $this->project('Agent board', $this->agent, Role::PROJECT_MANAGER, $this->agent);

        $html = $this->container['template']->render('Agents:dashboard/agent_projects', [
            'agent_projects' => $this->access()->madeByAgentsOf($this->owner),
        ]);

        $this->assertStringContainsString('Made by your agents', $html);
        $this->assertStringContainsString('Agent board', $html);
        $this->assertStringContainsString('carmelo.claude', $html);
        $this->assertSame('', trim($this->container['template']->render('Agents:dashboard/agent_projects', ['agent_projects' => []])));
    }
}
