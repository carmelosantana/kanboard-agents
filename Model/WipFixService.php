<?php
namespace Kanboard\Plugin\Agents\Model;

use Kanboard\Core\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Model\TaskModel;

// The one write path for the WIP view (Decisions 19-22), shared by the page's CSRF POST and the
// applyWipFix RPC. Guards, then moves/closes/assigns, then posts the 🧭 comment. Move provenance
// (MoveProvenanceSubscriber) records the move itself.
class WipFixService extends Base
{
    /** action => the flags that justify it */
    const ACTIONS = ['move_to_done' => ['donesubs', 'mismatch'], 'assign' => ['noowner']];

    /** oneClickable()'s permission memo: "pid:action:flag:column:owner" => bool */
    private array $mayFix = [];
    /** callerAssignees()' memo: the caller's own WipScope */
    private ?array $callerScope = null;

    /**
     * comment_id is 0 when an automatic action took the ticket out of the project before the comment.
     * @return array{ok: true, task_id: int, action: string, comment_id: int}
     *       | array{ok: false, reason: 'changed'|'not_flagged'|'forbidden'|'hold'|'invalid_assignee'|'no_done_column'}
     */
    public function apply($taskId, $action, $expectedDateModification, $assigneeId = null): array
    {
        $taskId = Params::id($taskId);
        if ($taskId === 0) {
            throw new \InvalidArgumentException('task_id must be a positive id');
        }
        if (! is_string($action) || ! isset(self::ACTIONS[$action])) {
            throw new \InvalidArgumentException('action must be one of '.implode('|', array_keys(self::ACTIONS)));
        }
        if (! is_int($expectedDateModification) && ! (is_string($expectedDateModification) && ctype_digit($expectedDateModification))) {
            throw new \InvalidArgumentException('expected_date_modification must be an integer timestamp');
        }
        $assignee = $assigneeId === null ? 0 : Params::id($assigneeId);
        if ($action === 'assign' && $assignee === 0) {
            throw new \InvalidArgumentException('assign needs assignee_id');
        }

        // Writes must be attributed: the app token (no session) never fixes.
        if (! $this->userSession->isLogged()) {
            return self::no('forbidden');
        }
        $task = $this->taskFinderModel->getById($taskId);
        if (empty($task)) {
            // Same answer as a task in a hidden project, so ids cannot be probed.
            return self::no('forbidden');
        }
        $pid = (int) $task['project_id'];
        $scope = (new WipScope($this->container))->resolve(null, 'all', [$pid]);
        if ($scope['project_ids'] !== [$pid]) {
            return self::no('forbidden');
        }
        if (! self::mayFixOwner((int) $task['owner_id'], $scope)) {
            return self::no('forbidden');
        }
        // Read visibility is not write permission: a project-viewer (or non-member) never fixes.
        if (! $this->mayWrite($pid)) {
            return self::no('forbidden');
        }
        if ((int) $task['date_modification'] !== (int) $expectedDateModification) {
            return self::no('changed');
        }

        $view = new WipView($this->container);
        $cat = new WipCatalogue();
        $now = time();
        // The lookback window is a display filter, not a guard: re-evaluate over the widest window
        // getWipFlags accepts, so any row a caller was shown can be fixed.
        $lookback = WipView::MAX_LOOKBACK_DAYS;
        $columns = (new WipQuery($this->container))->columns([$pid]);
        $facts = $view->facts($scope, $columns, $now - $lookback * 86400, $taskId);
        $fact = $facts[0] ?? null;

        if ($action === 'move_to_done' && $fact !== null && self::heldFromDone($fact['tags'])) {
            return self::no('hold');
        }
        $flags = $fact === null ? [] : WipFlagRules::evaluate($fact, $cat, $now, $lookback, $cat->available())['flags'];
        $flag = array_values(array_intersect(self::ACTIONS[$action], $flags))[0] ?? null;
        if ($flag === null) {
            return self::no('not_flagged');
        }

        if ($action === 'assign') {
            $candidates = $this->callerAssignees($pid, $scope);
            if (! isset($candidates[$assignee])) {
                return self::no('invalid_assignee');
            }
            if (! $this->mayChange('assign', $flag, $task, null)) {
                return self::no('forbidden');
            }
            if (! $this->taskModificationModel->update(['id' => $taskId, 'owner_id' => $assignee])) {
                return self::no('changed');
            }
            $label = 'Assign to '.$candidates[$assignee];
        } else {
            if ($columns[$pid]['done'] === []) {
                return self::no('no_done_column');
            }
            $done = $columns[$pid]['done'][0];
            if (! $this->mayChange('move_to_done', $flag, $task, $done)) {
                return self::no('forbidden');
            }
            $swimlane = (int) $task['swimlane_id'];
            if ((int) $task['column_id'] !== $done) {
                $position = $this->taskFinderModel->countByColumnAndSwimlaneId($pid, $done, $swimlane) + 1;
                // onlyOpen=false: a Closed-not-in-Done ticket moves and stays closed.
                if (! $this->taskPositionModel->movePosition($pid, $taskId, $done, $position, $swimlane, true, false)) {
                    return self::no('changed');
                }
            }
            if ($flag === 'donesubs' && ! $this->closeInDone($taskId, $pid, $done, $scope)) {
                return self::no('changed');
            }
            $label = 'Move to Done';
        }

        // The project's automatic actions have run by now. The caller may write in $pid, not where the ticket went.
        $commentId = $this->taskFinderModel->getProjectId($taskId) !== $pid ? 0 : $this->commentModel->create([
            'task_id' => $taskId,
            'user_id' => (int) $this->userSession->getId(),
            'comment' => self::comment($label, $cat->flag($flag)['label'], $this->userSession->getUsername()),
        ]);

        return ['ok' => true, 'task_id' => $taskId, 'action' => $action, 'comment_id' => (int) $commentId];
    }

    /**
     * Closes the ticket that apply() just moved, if it is still the caller's to close. The project's automatic actions
     * run as part of the move, and can take it to another project or column, give it to somebody else, or close it.
     */
    private function closeInDone(int $taskId, int $pid, int $done, array $scope): bool
    {
        $task = $this->taskFinderModel->getById($taskId);
        if (empty($task) || (int) $task['project_id'] !== $pid || (int) $task['column_id'] !== $done
            || ! self::mayFixOwner((int) $task['owner_id'], $scope)) {
            return false;
        }
        return (int) $task['is_active'] === TaskModel::STATUS_CLOSED || $this->taskStatusModel->close($taskId);
    }

    /** Tickets tagged `hold` or `wayfinder:*` are never moved to Done. */
    public static function heldFromDone(array $tags): bool
    {
        return in_array('hold', $tags, true) || WipFlagRules::hasWayfinder($tags);
    }

    /**
     * Can the current caller's one-click fix for a row's top flag succeed? The single guard behind
     * a row's fix.oneclick (WipView): the refusals apply() would otherwise return for it, using the
     * same guards (mayFixOwner, mayWrite, mayChange). $fact is a WipView::fact(); $columns its WipQuery::columns().
     */
    public function oneClickable(?string $flag, array $fact, bool $hasAssignee, WipCatalogue $cat, array $columns): bool
    {
        if ($flag === null || ! $cat->flag($flag)['oneclick']) {
            return false;
        }
        $action = self::actionFor($flag);
        if ($action === null || ($action === 'assign' ? ! $hasAssignee : self::heldFromDone($fact['tags']))) {
            return false;
        }
        $pid = $fact['project_id'];
        $done = $columns[$pid]['done'][0] ?? null;
        if ($action === 'move_to_done' && $done === null) {
            return false;
        }
        // The app token never writes; everyone else passes apply()'s ownership guard against their own scope.
        if (! $this->userSession->isLogged() || ! self::mayFixOwner($fact['owner_id'], $this->callerScope())) {
            return false;
        }
        // Permissions depend only on (project, action, flag, source column, owner): cached, as a view can hold many rows.
        $key = implode(':', [$pid, $action, $flag, $fact['column_id'], $fact['owner_id']]);
        return $this->mayFix[$key] ??= $this->mayWrite($pid) && $this->mayChange($action, $flag, $fact, $done);
    }

    /**
     * apply()'s ownership guard, shared with oneClickable(): the ticket is unowned or owned by someone in
     * the caller's own view (owner_ids); an agent caller additionally only fixes agent-owned tickets.
     * $scope is the caller's own WipScope (owner_ids and roster_agent_ids do not depend on project narrowing).
     */
    private static function mayFixOwner(int $owner, array $scope): bool
    {
        if ($owner === 0) {
            return true;
        }
        if (! in_array($owner, $scope['owner_ids'], true)) {
            return false;
        }
        return ! $scope['caller_is_agent'] || in_array($owner, $scope['roster_agent_ids'], true);
    }

    private static function actionFor(string $flag): ?string
    {
        foreach (self::ACTIONS as $action => $flags) {
            if (in_array($flag, $flags, true)) {
                return $action;
            }
        }
        return null;
    }

    /**
     * Who the current caller may assign a No-owner ticket on $projectId to: the set apply() checks,
     * and the one a row's hint must use whoever's view it is in. [] for the app token (it never writes).
     * $scope, when the caller already resolved its own WipScope, seeds the memo (see seedCallerScope).
     * @return array<int, string> uid => username
     */
    public function callerAssignees(int $projectId, ?array $scope = null): array
    {
        if (! $this->userSession->isLogged()) {
            return [];
        }
        if ($scope !== null) {
            $this->seedCallerScope($scope);
        }
        return $this->assignees($projectId, $this->callerScope());
    }

    /**
     * Hand over a WipScope already resolved for the caller's own view (owner_user_id null), so it
     * resolves once per request. Only its people, owner_ids, roster_agent_ids and caller_is_agent are
     * read, none of which depend on project narrowing. A memo already set is kept.
     */
    public function seedCallerScope(array $scope): void
    {
        $this->callerScope ??= $scope;
    }

    /** The caller's own WipScope, resolved once per instance. Logged-in callers only (the app token has no own view). */
    private function callerScope(): array
    {
        return $this->callerScope ??= (new WipScope($this->container))->resolve(null, 'all', null);
    }

    /**
     * Who a No-owner ticket on $projectId may be assigned to: the viewer or one of their Roster
     * agents, active and assignable on that project. @return array<int, string> uid => username
     */
    public function assignees(int $projectId, array $scope): array
    {
        $out = [];
        foreach ($scope['people'] as $uid => $person) {
            if ($this->projectPermissionModel->isAssignable($projectId, $uid)) {
                $out[$uid] = $person['username'];
            }
        }
        return $out;
    }

    /**
     * Custom project roles: core's own update / assignee / move / close restriction checks, as its controllers
     * use them. $task is a task or a WipView::fact(); $done is the target Done column (move_to_done only).
     */
    private function mayChange(string $action, string $flag, array $task, ?int $done): bool
    {
        $role = $this->helper->projectRole;
        if ($action === 'assign') {
            return $role->canUpdateTask($task) && $role->canChangeAssignee($task);
        }
        return $role->canMoveTask($task['project_id'], $task['column_id'], $done)
            && $this->mayMoveForItsOwner($task, $done)
            && ($flag !== 'donesubs' || $role->canChangeTaskStatusInColumn($task['project_id'], $done));
    }

    /**
     * A custom role's column moves can be limited to the caller's own tasks. canMoveTask() leaves that out: the board
     * applies it through isSortableColumn(), which stops at the first rule about the column. So ask both that and the
     * rules for this very move, which work in both directions.
     */
    private function mayMoveForItsOwner(array $task, int $done): bool
    {
        $src = (int) $task['column_id'];
        if ($src === $done || (int) $task['owner_id'] === (int) $this->userSession->getId()) {
            return true;
        }
        $pid = (int) $task['project_id'];
        $helper = $this->helper->projectRole;
        $role = $helper->getProjectUserRole($pid);
        if (! $this->role->isCustomProjectRole($role)) {
            return true;
        }
        foreach ($this->columnMoveRestrictionCacheDecorator->getSortableColumns($pid, $role) as $rule) {
            $columns = [(int) $rule['src_column_id'], (int) $rule['dst_column_id']];
            if ((int) $rule['only_assigned'] === 1 && in_array($src, $columns, true) && in_array($done, $columns, true)) {
                return false;
            }
        }
        return $helper->isSortableColumn($pid, $src, (int) $task['owner_id']);
    }

    /** Read visibility is not write permission: app-admin, or a project role other than viewer. */
    private function mayWrite(int $projectId): bool
    {
        if ($this->userSession->isAdmin()) {
            return true;
        }
        $role = $this->projectUserRoleModel->getUserRole($projectId, (int) $this->userSession->getId());
        return $role !== '' && $role !== Role::PROJECT_VIEWER;
    }

    public static function comment(string $action, string $flagLabel, string $user): string
    {
        return '🧭 WIP view: '.$action.' ('.$flagLabel.') by '.$user;
    }

    private static function no(string $reason): array
    {
        return ['ok' => false, 'reason' => $reason];
    }
}
