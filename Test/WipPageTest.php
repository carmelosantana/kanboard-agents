<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/WipFixture.php';

use KanboardTests\units\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Agents\Model\WipCatalogue;
use Kanboard\Plugin\Agents\Model\WipFixService;
use Kanboard\Plugin\Agents\Model\WipView;

// Renders the page templates with a real envelope: both layouts, the one-click forms, no inline JS.
class WipPageTest extends Base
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
        $this->actAs($this->carmelo);
    }

    private function render(string $view): string
    {
        [$env, $scope] = (new WipView($this->container))->build(null, 'all', null, true);
        $fix = new WipFixService($this->container);
        return $this->container['template']->render('Agents:wip/index', [
            'env' => $env, 'scope' => $scope, 'view' => $view,
            'catalogue' => (new WipCatalogue())->flags(),
            'assignees' => [$this->pid => $fix->assignees($this->pid, $scope)],
        ]);
    }

    private function board(): array
    {
        $closed = $this->task($this->pid, 'In progress', $this->claude, 'closed early');
        $this->touch($closed, ['is_active' => 0, 'date_completed' => time() - 3600]);
        $unowned = $this->task($this->pid, 'In progress', 0, 'nobody owns me');
        $plain = $this->task($this->pid, 'In progress', $this->carmelo, 'quiet one');
        return [$closed, $unowned, $plain];
    }

    public function testQueueRendersRowsFormsAndNoInlineScript(): void
    {
        [$closed, $unowned, $plain] = $this->board();
        $html = $this->render('queue');
        $this->assertStringContainsString('agents-wip-queue', $html);
        $this->assertStringContainsString('closed early', $html);
        $this->assertStringContainsString('name="fix_action" value="move_to_done"', $html);
        $this->assertStringContainsString('name="fix_action" value="assign"', $html);
        $this->assertStringContainsString('<option value="'.$this->claude.'">carmelo.claude</option>', $html);
        $this->assertStringContainsString('name="csrf_token"', $html);
        $this->assertMatchesRegularExpression('/<tr class="[^"]*agents-wip-unflagged/', $html);
        $this->assertStringContainsString('plugins/Agents/Assets/wip.js', $html);
        $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)[^>]*>/', $html, 'inline <script> breaks under CSP');
        $this->assertDoesNotMatchRegularExpression('/\son[a-z]+="/', $html, 'inline event handlers break under CSP');
        $this->assertStringContainsString('<b>—</b> Merged PR, still open', $html);
    }

    public function testOwnersViewGroupsByOwner(): void
    {
        $this->board();
        $html = $this->render('owners');
        $this->assertStringContainsString('agents-wip-lanes', $html);
        $this->assertStringContainsString('<b>carmelo.claude</b>', $html);
        $this->assertStringContainsString('<b>Unowned</b>', $html);
        $this->assertStringContainsString('<b>carmelo</b>', $html);
    }

    public function testNoOwnerWithNobodyAssignableRendersALinkNotADeadForm(): void
    {
        $q = $this->project('Q', [$this->carmelo => Role::PROJECT_VIEWER, $this->claude => Role::PROJECT_VIEWER]);
        $this->task($q, 'In progress', 0, 'nobody can take me');
        $html = $this->render('queue');
        $this->assertStringContainsString('nobody can take me', $html);
        $this->assertStringNotContainsString('name="assignee_id"', $html);
        $this->assertStringContainsString('Assign →', $html);
    }

    public function testDisabledOwnerRendersAnAssignLink(): void
    {
        $t = $this->task($this->pid, 'In progress', $this->claude, 'orphaned by a disabled agent');
        $this->touch($t, ['is_active' => 0, 'date_completed' => time() - 3600]);
        $this->container['userModel']->disable($this->claude);
        $html = $this->render('queue');
        $this->assertStringContainsString('orphaned by a disabled agent', $html);
        $this->assertStringContainsString('Assign →', $html);
        $this->assertStringNotContainsString('name="fix_action"', $html);
    }

    public function testEmptyViewSaysSo(): void
    {
        $this->assertStringContainsString('Nothing in progress', $this->render('queue'));
    }

    public function testBadgeCountsFlaggedAndRendersNothingAtZero(): void
    {
        $view = new WipView($this->container);
        $this->assertSame(0, $view->flaggedCount());
        $this->assertSame('', trim($this->container['template']->render('Agents:layout/badge', ['wip_flagged' => 0])));
        $this->board();
        $this->assertSame(2, $view->flaggedCount(time() + 60));
        $badge = $this->container['template']->render('Agents:layout/badge', ['wip_flagged' => 2]);
        $this->assertStringContainsString('2 flagged', $badge);
        $this->assertStringContainsString('agents-wip-badge-bar', $badge);
        // In Harbor's header status slot the badge is a bare header control, with no bar around it.
        $inHeader = $this->container['template']->render('Agents:layout/badge', ['wip_flagged' => 2, 'wip_in_header' => true]);
        $this->assertStringContainsString('agents-wip-badge--header', $inHeader);
        $this->assertStringNotContainsString('agents-wip-badge-bar', $inHeader);
        // There it is a flag with the count in a pill; the words live in the label, not on screen.
        $this->assertStringContainsString('<span class="agents-wip-badge-count" aria-hidden="true">2</span>', $inHeader);
        $this->assertStringContainsString('aria-label="2 flagged work in progress"', $inHeader);
        $this->assertSame('', trim(strip_tags(str_replace('>2<', '><', $inHeader))));
        $this->assertStringContainsString(
            '>99+<',
            $this->container['template']->render('Agents:layout/badge', ['wip_flagged' => 120, 'wip_in_header' => true])
        );
        $this->assertSame('', trim($this->container['template']->render('Agents:layout/badge', ['wip_flagged' => 0, 'wip_in_header' => true])));
        $this->actAsAppToken();
        $this->assertSame(0, $view->flaggedCount());
    }

    public function testTheBadgeIsCountedOnceAMinuteForEachViewer(): void
    {
        $view = new WipView($this->container);
        $this->board();
        $now = time();
        $this->assertSame(2, $view->flaggedCount($now));

        $this->task($this->pid, 'In progress', 0, 'one more nobody owns');
        $before = $this->container['db']->getStatementHandler()->getNbQueries();
        $this->assertSame(2, (new WipView($this->container))->flaggedCount($now + 59), 'the next pages reuse the count');
        $this->assertSame($before, $this->container['db']->getStatementHandler()->getNbQueries());
        $this->assertSame(3, $view->flaggedCount($now + 60));

        // The same browser can change hands without a new session.
        $this->actAs($this->user('visitor'));
        $this->assertSame(0, $view->flaggedCount($now + 61));
        $this->actAs($this->carmelo);
        $this->assertSame(3, $view->flaggedCount($now + 62));
    }

    public function testNothingFlaggedIsRememberedToo(): void
    {
        $view = new WipView($this->container);
        $now = time();
        $this->assertSame(0, $view->flaggedCount($now));
        $before = $this->container['db']->getStatementHandler()->getNbQueries();
        $this->assertSame(0, $view->flaggedCount($now + 30));
        $this->assertSame($before, $this->container['db']->getStatementHandler()->getNbQueries());
    }

    public function testAFailedCountIsNotRemembered(): void
    {
        $view = new class($this->container) extends WipView {
            public bool $broken = true;

            public function flags($ownerUserId = null, $scope = 'all', $projectIds = null, $includeUnflagged = false, $closedLookbackDays = null, ?int $now = null): array
            {
                return $this->broken ? throw new \RuntimeException('no such table') : parent::flags();
            }
        };
        $this->board();
        $this->assertSame(0, $view->flaggedCount());
        $view->broken = false;
        $this->assertSame(2, $view->flaggedCount());
    }

    /** The page has just counted: a fix made there must not leave the old number above it. */
    public function testTheWorkPageRefreshesTheBadge(): void
    {
        $view = new WipView($this->container);
        $this->assertSame(0, $view->flaggedCount());
        $this->board();
        $this->assertSame(0, $view->flaggedCount());

        $shown = '';
        $this->container['request'] = new \Kanboard\Core\Http\Request($this->container, [], [], [], [], []);
        $this->container['response'] = $this->getMockBuilder(\Kanboard\Core\Http\Response::class)
            ->setConstructorArgs([$this->container])->onlyMethods(['html'])->getMock();
        $this->container['response']->expects($this->once())->method('html')
            ->willReturnCallback(function (string $html) use (&$shown): void { $shown = $html; });
        (new \Kanboard\Plugin\Agents\Controller\WipController($this->container))->index();

        $this->assertStringContainsString('closed early', $shown);
        $this->assertSame(2, $view->flaggedCount());
    }

    /** @return list<string> what each copy button puts on the clipboard */
    private function copied(string $sessionId): array
    {
        $task = $this->task($this->pid, 'In progress', $this->claude, 'located');
        $this->container['taskMetadataModel']->save($task, [
            'loc_state' => 'ended', 'loc_host' => 'laptop', 'loc_session_id' => $sessionId,
        ]);
        preg_match_all('/data-copy="([^"]*)"/', $this->render('queue'), $matches);

        return array_map(static fn (string $value): string => html_entity_decode($value, ENT_QUOTES), $matches[1]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('sessionIds')]
    public function testASessionIdCanBeCopied(string $sessionId): void
    {
        $this->assertSame([$sessionId, 'claude --resume '.$sessionId], $this->copied($sessionId));
    }

    public static function sessionIds(): iterable
    {
        yield 'uuid' => ['0f9b1c2d-3e4f-4a5b-8c6d-7e8f9a0b1c2d'];
        yield 'short name' => ['codex-4821'];
        yield 'dots and underscores' => ['run_12.b'];
    }

    /** Any project member can write this value, and the copied text is pasted into a terminal. */
    #[\PHPUnit\Framework\Attributes\DataProvider('notSessionIds')]
    public function testAnythingElseGetsNoCopyButton(string $value): void
    {
        $this->assertSame([], $this->copied($value));
    }

    public static function notSessionIds(): iterable
    {
        yield 'second command' => ['fixture; printf clipboard_probe'];
        yield 'substitution' => ['$(printf clipboard_probe)'];
        yield 'backticks' => ['`printf clipboard_probe`'];
        yield 'pipe' => ['a|b'];
        yield 'new line' => ["fixture\nprintf clipboard_probe"];
        yield 'new line at the end' => ["fixture\n"];
        yield 'option' => ['--dangerously-skip-permissions'];
        yield 'space' => ['a b'];
        yield 'quote' => ["a'b"];
        yield 'windows variable' => ['%PATH%'];
        yield 'too long' => [str_repeat('a', 129)];
    }
}
