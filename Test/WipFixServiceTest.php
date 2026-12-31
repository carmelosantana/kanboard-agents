<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/WipFixture.php';

use KanboardTests\units\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Model\ProjectRoleRestrictionModel;
use Kanboard\Model\TaskModel;
use Kanboard\Model\TaskModificationModel;
use Kanboard\Model\TaskPositionModel;
use Kanboard\Plugin\Agents\Api\AgentsWipProcedure;
use Kanboard\Plugin\Agents\Model\WipCatalogue;
use Kanboard\Plugin\Agents\Model\WipFixService;
use Kanboard\Plugin\Agents\Model\WipQuery;
use Kanboard\Plugin\Agents\Model\WipScope;
use Kanboard\Plugin\Agents\Model\WipView;
use Kanboard\Plugin\Agents\Subscriber\MoveProvenanceSubscriber;
use PHPUnit\Framework\Attributes\DataProvider;

class WipFixServiceTest extends Base
{
    use WipFixture;

    private int $carmelo; private int $claude; private int $pid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootAgents();
        $this->carmelo = $this->user('carmelo');
        $this->claude = $this->agentOf($this->carmelo, 'carmelo.claude');
        $this->pid = $this->project('P', [$this->carmelo => Role::PROJECT_MEMBER, $this->claude => Role::PROJECT_MEMBER]);
        (new MoveProvenanceSubscriber($this->container))->register();
        $this->actAs($this->carmelo);
    }

    private function fix(int $tid, string $action, ?int $assignee = null, ?int $expected = null): array
    {
        $expected = $expected ?? (int) $this->container['taskFinderModel']->getById($tid)['date_modification'];
        return (new AgentsWipProcedure($this->container))->applyWipFix($tid, $action, $expected, $assignee);
    }

    private function closedOutsideDone(int $owner): int
    {
        $t = $this->task($this->pid, 'In progress', $owner);
        $this->touch($t, ['is_active' => 0, 'date_completed' => time() - 86400]);
        return $t;
    }

    private function allSubtasksDone(int $owner): int
    {
        $t = $this->task($this->pid, 'In progress', $owner);
        $this->subtask($t, 'a', 2);
        $this->subtask($t, 'b', 2);
        return $t;
    }

    private function task_(int $tid): array
    {
        return $this->container['taskFinderModel']->getById($tid);
    }

    private function lastComment(int $tid): string
    {
        $all = $this->container['commentModel']->getAll($tid);
        return end($all)['comment'];
    }

    public function testMismatchMovesToDoneAndStaysClosed(): void
    {
        $t = $this->closedOutsideDone($this->carmelo);
        $r = $this->fix($t, 'move_to_done');
        $this->assertTrue($r['ok']);
        $this->assertSame(['ok', 'task_id', 'action', 'comment_id'], array_keys($r));
        $task = $this->task_($t);
        $this->assertSame($this->col($this->pid, 'Done'), (int) $task['column_id']);
        $this->assertSame(0, (int) $task['is_active']);
        $this->assertSame('🧭 WIP view: Move to Done (Closed, not in Done) by carmelo', $this->lastComment($t));
        $this->assertSame('human', $this->container['taskMetadataModel']->get($t, 'moved_by_kind'));
    }

    public function testDonesubsMovesToDoneAndCloses(): void
    {
        $t = $this->allSubtasksDone($this->claude);
        $this->assertTrue($this->fix($t, 'move_to_done')['ok']);
        $task = $this->task_($t);
        $this->assertSame($this->col($this->pid, 'Done'), (int) $task['column_id']);
        $this->assertSame(0, (int) $task['is_active']);
        $this->assertSame('🧭 WIP view: Move to Done (All subtasks done) by carmelo', $this->lastComment($t));
    }

    public function testDonesubsAlreadyInDoneJustCloses(): void
    {
        $t = $this->task($this->pid, 'Done', $this->carmelo);
        $this->subtask($t, 'a', 2);
        $this->assertTrue($this->fix($t, 'move_to_done')['ok']);
        $this->assertSame(0, (int) $this->task_($t)['is_active']);
        $this->assertSame($this->col($this->pid, 'Done'), (int) $this->task_($t)['column_id']);
    }

    public function testNoDoneColumnIsRefusedNotCrashed(): void
    {
        $this->container['columnModel']->update($this->col($this->pid, 'Done'), 'Shipped');
        $t = $this->allSubtasksDone($this->carmelo);
        $this->assertSame(['ok' => false, 'reason' => 'no_done_column'], $this->fix($t, 'move_to_done'));
        $this->assertSame(1, (int) $this->task_($t)['is_active']);
    }

    public function testDoubleSubmitIsRefusedNotAppliedTwice(): void
    {
        $t = $this->closedOutsideDone($this->carmelo);
        $expected = (int) $this->task_($t)['date_modification'];
        $this->assertTrue($this->fix($t, 'move_to_done', null, $expected)['ok']);
        // Same form posted again: either the timestamp moved (changed) or the flag is gone (not_flagged).
        $again = $this->fix($t, 'move_to_done', null, $expected);
        $this->assertFalse($again['ok']);
        $this->assertContains($again['reason'], ['changed', 'not_flagged']);
        $this->assertCount(1, $this->container['commentModel']->getAll($t));
    }

    public function testAssignSetsOwnerToARosterAgent(): void
    {
        $t = $this->task($this->pid, 'In progress');
        $r = $this->fix($t, 'assign', $this->claude);
        $this->assertTrue($r['ok']);
        $this->assertSame($this->claude, (int) $this->task_($t)['owner_id']);
        $this->assertSame('🧭 WIP view: Assign to carmelo.claude (No owner) by carmelo', $this->lastComment($t));
    }

    public function testAssignRefusesSomeoneOutsideTheRoster(): void
    {
        $stranger = $this->user('stranger');
        $this->container['projectUserRoleModel']->addUser($this->pid, $stranger, Role::PROJECT_MEMBER);
        $t = $this->task($this->pid, 'In progress');
        $this->assertSame(['ok' => false, 'reason' => 'invalid_assignee'], $this->fix($t, 'assign', $stranger));
        $this->assertSame(0, (int) $this->task_($t)['owner_id']);
    }

    public function testAssignRefusesARosterAgentWhoIsNotAMember(): void
    {
        $codex = $this->agentOf($this->carmelo, 'carmelo.codex', 'codex');
        $t = $this->task($this->pid, 'In progress');
        $this->assertSame('invalid_assignee', $this->fix($t, 'assign', $codex)['reason']);
    }

    public function testChangedWhenDateModificationMoved(): void
    {
        $t = $this->closedOutsideDone($this->carmelo);
        $stale = (int) $this->task_($t)['date_modification'] - 5;
        $this->assertSame(['ok' => false, 'reason' => 'changed'], $this->fix($t, 'move_to_done', null, $stale));
    }

    public function testNotFlaggedWhenTheFlagNoLongerHolds(): void
    {
        $t = $this->task($this->pid, 'In progress', $this->carmelo);
        $this->subtask($t, 'a', 2);
        $this->subtask($t, 'b', 0);
        $this->assertSame(['ok' => false, 'reason' => 'not_flagged'], $this->fix($t, 'move_to_done'));
        $this->assertSame('not_flagged', $this->fix($this->task($this->pid, 'In progress', $this->carmelo), 'assign', $this->claude)['reason']);
    }

    public function testLookbackIsNotAGuardForOlderClosedTickets(): void
    {
        // A getWipFlags caller with closed_lookback_days=60 sees this row; the fix must not refuse it.
        $t = $this->task($this->pid, 'In progress', $this->carmelo);
        $this->touch($t, ['is_active' => 0, 'date_completed' => time() - 60 * 86400]);
        $this->assertTrue($this->fix($t, 'move_to_done')['ok']);
        $this->assertSame($this->col($this->pid, 'Done'), (int) $this->task_($t)['column_id']);
    }

    public function testHoldAndWayfinderAreNeverMovedToDone(): void
    {
        $hold = $this->closedOutsideDone($this->carmelo);
        $this->tags($this->pid, $hold, ['hold']);
        $this->assertSame(['ok' => false, 'reason' => 'hold'], $this->fix($hold, 'move_to_done'));
        $map = $this->closedOutsideDone($this->carmelo);
        $this->tags($this->pid, $map, ['wayfinder:map']);
        $this->assertSame('hold', $this->fix($map, 'move_to_done')['reason']);
        $this->assertNotSame($this->col($this->pid, 'Done'), (int) $this->task_($map)['column_id']);
    }

    public function testAppTokenIsRefused(): void
    {
        $t = $this->closedOutsideDone($this->carmelo);
        $this->actAsAppToken();
        $this->assertSame(['ok' => false, 'reason' => 'forbidden'], $this->fix($t, 'move_to_done'));
    }

    public function testOtherUsersTicketIsForbidden(): void
    {
        $stranger = $this->user('stranger');
        $t = $this->closedOutsideDone($stranger);
        $this->assertSame('forbidden', $this->fix($t, 'move_to_done')['reason']);
    }

    public function testProjectOutsideReachIsForbidden(): void
    {
        $hidden = $this->project('Hidden');
        $t = $this->task($hidden, 'In progress', $this->carmelo);
        $this->touch($t, ['is_active' => 0, 'date_completed' => time()]);
        $this->assertSame('forbidden', $this->fix($t, 'move_to_done')['reason']);
    }

    public function testProjectViewerMayNotWrite(): void
    {
        $t = $this->closedOutsideDone($this->carmelo);
        $this->container['projectUserRoleModel']->changeUserRole($this->pid, $this->carmelo, Role::PROJECT_VIEWER);
        $this->assertSame(['ok' => false, 'reason' => 'forbidden'], $this->fix($t, 'move_to_done'));
        $this->assertNotSame($this->col($this->pid, 'Done'), (int) $this->task_($t)['column_id']);
        $this->assertSame([], $this->container['commentModel']->getAll($t));
    }

    public function testCustomRoleMoveRestrictionIsHonoured(): void
    {
        $t = $this->closedOutsideDone($this->carmelo);
        $roleId = $this->container['projectRoleModel']->create($this->pid, 'no-move');
        $this->container['projectRoleRestrictionModel']->create($this->pid, $roleId, ProjectRoleRestrictionModel::RULE_TASK_MOVE);
        $this->container['projectUserRoleModel']->changeUserRole($this->pid, $this->carmelo, 'no-move');
        $this->assertSame(['ok' => false, 'reason' => 'forbidden'], $this->fix($t, 'move_to_done'));
        $this->assertNotSame($this->col($this->pid, 'Done'), (int) $this->task_($t)['column_id']);
        $this->assertSame([], $this->container['commentModel']->getAll($t));
    }

    /** Move rules of a custom role as [from, to, only their own tasks], in the order they were made. */
    public static function ownTasksOnly(): array
    {
        return [
            'the rule for this move' => [[['In progress', 'Done', true]]],
            'made for the way back' => [[['Done', 'In progress', true]]],
            'after a rule for another column' => [[['In progress', 'Backlog', false], ['In progress', 'Done', true]]],
            'not draggable on the board' => [[['In progress', 'Backlog', true], ['In progress', 'Done', false]]],
        ];
    }

    #[DataProvider('ownTasksOnly')]
    public function testCustomRoleMayMoveOnlyItsOwnTasks(array $rules): void
    {
        $this->moveRules($rules);
        $others = [$this->closedOutsideDone($this->claude), $this->allSubtasksDone($this->claude), $this->allSubtasksDone(0)];
        foreach ($others as $t) {
            $before = $this->task_($t);
            $this->assertSame(['ok' => false, 'reason' => 'forbidden'], $this->fix($t, 'move_to_done'));
            $this->assertSame($before, $this->task_($t));
            $this->assertSame([], $this->container['commentModel']->getAll($t));
        }
        $own = $this->allSubtasksDone($this->carmelo);
        $this->assertTrue($this->fix($own, 'move_to_done')['ok']);
        $this->assertSame([$this->col($this->pid, 'Done'), 0], [(int) $this->task_($own)['column_id'], (int) $this->task_($own)['is_active']]);
    }

    /** A ticket already in Done only closes, so rules about moving say nothing about it. */
    public function testMoveRulesDoNotStopClosingInDone(): void
    {
        $t = $this->task($this->pid, 'Done', $this->claude);
        $this->subtask($t, 'a', 2);
        $this->moveRules([['In progress', 'Done', true]]);
        $this->assertTrue($this->fix($t, 'move_to_done')['ok']);
        $this->assertSame(0, (int) $this->task_($t)['is_active']);
    }

    private function moveRules(array $rules): void
    {
        $roleId = $this->container['projectRoleModel']->create($this->pid, 'own-moves');
        foreach ($rules as [$from, $to, $own]) {
            $this->container['columnMoveRestrictionModel']->create($this->pid, $roleId, $this->col($this->pid, $from), $this->col($this->pid, $to), $own);
        }
        $this->container['projectUserRoleModel']->changeUserRole($this->pid, $this->carmelo, 'own-moves');
    }

    /** One of the project's automatic actions, as a project manager sets it up. */
    private function automatic(string $action, string $event, array $params): void
    {
        $this->container['actionModel']->create([
            'project_id' => $this->pid, 'event_name' => $event, 'action_name' => '\\Kanboard\\Action\\'.$action, 'params' => $params,
        ]);
        $this->container['actionManager']->attachEvents();
    }

    /** Taken to a project the caller cannot see as soon as it enters Done: nothing more is written there. */
    public function testATicketThatLeavesTheProjectOnTheWayIsNotClosedThere(): void
    {
        $elsewhere = $this->project('Private');
        $this->automatic('TaskMoveAnotherProject', TaskModel::EVENT_MOVE_COLUMN, ['column_id' => $this->col($this->pid, 'Done'), 'project_id' => $elsewhere]);
        $t = $this->allSubtasksDone($this->claude);
        $this->assertSame(['ok' => false, 'reason' => 'changed'], $this->fix($t, 'move_to_done'));
        $this->assertSame([$elsewhere, 1], [(int) $this->task_($t)['project_id'], (int) $this->task_($t)['is_active']]);
        $this->assertSame([], $this->container['commentModel']->getAll($t));
    }

    public static function leavingAfterTheFix(): array
    {
        return ['when it enters Done' => [TaskModel::EVENT_MOVE_COLUMN, 'mismatch'], 'when it is closed' => [TaskModel::EVENT_CLOSE, 'donesubs']];
    }

    /** The fix itself is done by then, but its comment would land in a project the caller cannot see. */
    #[DataProvider('leavingAfterTheFix')]
    public function testNoCommentFollowsATicketOutOfTheProject(string $event, string $flag): void
    {
        $elsewhere = $this->project('Private');
        $this->automatic('TaskMoveAnotherProject', $event, ['column_id' => $this->col($this->pid, 'Done'), 'project_id' => $elsewhere]);
        $t = $flag === 'mismatch' ? $this->closedOutsideDone($this->claude) : $this->allSubtasksDone($this->claude);
        $this->assertSame(['ok' => true, 'task_id' => $t, 'action' => 'move_to_done', 'comment_id' => 0], $this->fix($t, 'move_to_done'));
        $this->assertSame([$elsewhere, 1], [(int) $this->task_($t)['project_id'], (int) $this->task_($t)['is_active']], 'Kanboard reopens it there');
        $this->assertSame([], $this->container['commentModel']->getAll($t));
    }

    public function testNoCommentFollowsAnAssignedTicketOutOfTheProject(): void
    {
        $elsewhere = $this->project('Private');
        $this->container['dispatcher']->addListener(TaskModel::EVENT_ASSIGNEE_CHANGE, function ($event) use ($elsewhere): void {
            $this->container['taskProjectMoveModel']->moveToProject($event->getTaskId(), $elsewhere);
        });
        $t = $this->task($this->pid, 'In progress');
        $this->assertSame(0, $this->fix($t, 'assign', $this->claude)['comment_id']);
        $this->assertSame($elsewhere, (int) $this->task_($t)['project_id']);
        $this->assertSame([], $this->container['commentModel']->getAll($t));
    }

    /** Given to somebody outside the caller's view on the way: closing it is up to them. */
    public function testATicketThatGetsAnotherOwnerOnTheWayStaysOpen(): void
    {
        $other = $this->user('dana');
        $this->container['projectUserRoleModel']->addUser($this->pid, $other, Role::PROJECT_MEMBER);
        $this->automatic('TaskAssignSpecificUser', TaskModel::EVENT_MOVE_COLUMN, ['column_id' => $this->col($this->pid, 'Done'), 'user_id' => $other]);
        $t = $this->allSubtasksDone($this->claude);
        $this->assertSame(['ok' => false, 'reason' => 'changed'], $this->fix($t, 'move_to_done'));
        $this->assertSame([$other, 1], [(int) $this->task_($t)['owner_id'], (int) $this->task_($t)['is_active']]);
        $this->assertSame([], $this->container['commentModel']->getAll($t));
    }

    /** The right to close was checked for Done, not for the column another action chose. */
    public function testATicketMovedOnFromDoneStaysOpen(): void
    {
        $this->container['dispatcher']->addListener(TaskModel::EVENT_MOVE_COLUMN, function ($event): void {
            if ((int) $event['task']['column_id'] === $this->col($this->pid, 'Done')) {
                $this->container['taskPositionModel']->movePosition($this->pid, $event->getTaskId(), $this->col($this->pid, 'Backlog'), 1);
            }
        });
        $t = $this->allSubtasksDone($this->claude);
        $this->assertSame(['ok' => false, 'reason' => 'changed'], $this->fix($t, 'move_to_done'));
        $this->assertSame([$this->col($this->pid, 'Backlog'), 1], [(int) $this->task_($t)['column_id'], (int) $this->task_($t)['is_active']]);
    }

    public function testATicketClosedByAnAutomaticActionIsNotClosedTwice(): void
    {
        $this->automatic('TaskCloseColumn', TaskModel::EVENT_MOVE_COLUMN, ['column_id' => $this->col($this->pid, 'Done')]);
        $closed = 0;
        $this->container['dispatcher']->addListener(TaskModel::EVENT_CLOSE, function () use (&$closed): void {
            $closed++;
        });
        $t = $this->allSubtasksDone($this->claude);
        $this->assertTrue($this->fix($t, 'move_to_done')['ok']);
        $this->assertSame([1, 0], [$closed, (int) $this->task_($t)['is_active']]);
        $this->assertStringStartsWith('🧭 WIP view: Move to Done', $this->lastComment($t));
    }

    public function testAnAssignmentThatFailsIsNotReportedAsDone(): void
    {
        $t = $this->task($this->pid, 'In progress');
        $update = $this->createMock(TaskModificationModel::class);
        $update->method('update')->willReturn(false);
        unset($this->container['taskModificationModel']);
        $this->container['taskModificationModel'] = $update;
        $this->assertSame(['ok' => false, 'reason' => 'changed'], $this->fix($t, 'assign', $this->claude));
        $this->assertSame([], $this->container['commentModel']->getAll($t));
    }

    public function testAMoveThatFailsIsNotReportedAsDone(): void
    {
        $t = $this->allSubtasksDone($this->claude);
        $move = $this->createMock(TaskPositionModel::class);
        $move->method('movePosition')->willReturn(false);
        unset($this->container['taskPositionModel']);
        $this->container['taskPositionModel'] = $move;
        $this->assertSame(['ok' => false, 'reason' => 'changed'], $this->fix($t, 'move_to_done'));
        $this->assertSame(1, (int) $this->task_($t)['is_active']);
        $this->assertSame([], $this->container['commentModel']->getAll($t));
    }

    public function testCustomRoleAssigneeRestrictionIsHonoured(): void
    {
        $t = $this->task($this->pid, 'In progress');
        $roleId = $this->container['projectRoleModel']->create($this->pid, 'no-assign');
        $this->container['projectRoleRestrictionModel']->create($this->pid, $roleId, ProjectRoleRestrictionModel::RULE_TASK_CHANGE_ASSIGNEE);
        $this->container['projectUserRoleModel']->changeUserRole($this->pid, $this->carmelo, 'no-assign');
        $this->assertSame(['ok' => false, 'reason' => 'forbidden'], $this->fix($t, 'assign', $this->claude));
        $this->assertSame(0, (int) $this->task_($t)['owner_id']);
    }

    /** "Can only update their own tasks" covers giving a ticket an owner, as on Kanboard's own pages. */
    public function testCustomRoleUpdateRestrictionIsHonoured(): void
    {
        $t = $this->task($this->pid, 'In progress');
        $roleId = $this->container['projectRoleModel']->create($this->pid, 'own-only');
        $this->container['projectRoleRestrictionModel']->create($this->pid, $roleId, ProjectRoleRestrictionModel::RULE_TASK_UPDATE_ASSIGNED);
        $this->container['projectUserRoleModel']->changeUserRole($this->pid, $this->carmelo, 'own-only');
        foreach ([$this->claude, $this->carmelo] as $assignee) {
            $this->assertSame(['ok' => false, 'reason' => 'forbidden'], $this->fix($t, 'assign', $assignee));
        }
        $this->assertSame(0, (int) $this->task_($t)['owner_id']);
        $this->assertSame([], $this->container['commentModel']->getAll($t));
    }

    public function testAdminWhoIsNotAMemberMayFix(): void
    {
        $admin = $this->user('boss', Role::APP_ADMIN);
        $t = $this->closedOutsideDone($admin);
        $this->actAs($admin);
        $this->assertTrue($this->fix($t, 'move_to_done')['ok']);
    }

    public function testAgentCallerMayNotFixAHumansTicket(): void
    {
        $human = $this->closedOutsideDone($this->carmelo);
        $agents = $this->closedOutsideDone($this->claude);
        $this->actAs($this->claude);
        $this->assertSame('forbidden', $this->fix($human, 'move_to_done')['reason']);
        $this->assertTrue($this->fix($agents, 'move_to_done')['ok']);
        $this->assertSame('🧭 WIP view: Move to Done (Closed, not in Done) by carmelo.claude', $this->lastComment($agents));
    }

    // The caller's scope resolves once per request: a pre-resolved scope seeds the memo and later calls reuse it.
    public function testCallerAssigneesSeedsAndReusesThePassedScope(): void
    {
        $scope = (new WipScope($this->container))->resolve(null, 'all', null);
        unset($scope['people'][$this->carmelo]); // a marker: a fresh resolve would include carmelo
        $fixer = new WipFixService($this->container);
        $this->assertSame([$this->claude => 'carmelo.claude'], $fixer->callerAssignees($this->pid, $scope));
        $this->assertSame([$this->claude => 'carmelo.claude'], $fixer->callerAssignees($this->pid));
    }

    public function testOneClickableUsesTheSeededCallerScope(): void
    {
        $t = $this->closedOutsideDone($this->carmelo);
        $columns = (new WipQuery($this->container))->columns([$this->pid]);
        $fact = WipView::fact($this->task_($t) + ['project_name' => 'P', 'last_comment' => null, 'sub_total' => 0, 'sub_done' => 0, 'sub_prog' => 0],
            $columns, ['roster_agent_ids' => [$this->claude], 'agent_projects' => [$this->pid]], [], []);
        $fixer = new WipFixService($this->container);
        $this->assertTrue($fixer->oneClickable('mismatch', $fact, false, new WipCatalogue(), $columns));
        $scope = (new WipScope($this->container))->resolve(null, 'all', null);
        $scope['owner_ids'] = []; // a marker: carmelo's own row is out of this seeded scope
        $seeded = new WipFixService($this->container);
        $seeded->seedCallerScope($scope);
        $this->assertFalse($seeded->oneClickable('mismatch', $fact, false, new WipCatalogue(), $columns));
    }

    public function testMalformedInputThrowsInvalidArgument(): void
    {
        $t = $this->closedOutsideDone($this->carmelo);
        $rpc = new AgentsWipProcedure($this->container);
        foreach ([[0, 'move_to_done', 1], [$t, 'delete', 1], [$t, 'move_to_done', 'soon'], [$t, 'assign', 1, null]] as $args) {
            try {
                $rpc->applyWipFix(...$args);
                $this->fail('accepted '.json_encode($args));
            } catch (\InvalidArgumentException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
