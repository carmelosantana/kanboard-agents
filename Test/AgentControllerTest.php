<?php
require_once 'tests/units/Base.php';
use KanboardTests\units\Base;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Plugin\Agents\Controller\AgentController;
use Kanboard\Plugin\Agents\Model\AgentTable;

class AgentControllerTest extends Base
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../Schema/Sqlite.php';
        \Kanboard\Plugin\Agents\Schema\version_1($this->container['db']->getConnection());
        \Kanboard\Plugin\Agents\Schema\version_4($this->container['db']->getConnection());
        \Kanboard\Plugin\Agents\Schema\version_5($this->container['db']->getConnection());
        \Kanboard\Plugin\Agents\Schema\version_6($this->container['db']->getConnection());
        $_SESSION['user'] = $this->container['userModel']->getById(1);
        $this->container['response'] = $this->createMock(Response::class);
    }

    private function post(array $post): void
    {
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'POST'], [], $post, [], []);
    }

    public function testCreateAcceptsTheFormBodyCsrfToken(): void
    {
        // The My Agents form sends csrf_token in the POST body, not the query string.
        $this->post(['csrf_token' => $this->container['token']->getCSRFToken(), 'kind' => 'codex', 'label' => '']);

        (new AgentController($this->container))->create();

        $this->assertCount(1, (new AgentTable($this->container))->getByOwner(1));
    }

    public function testAdoptKindIsADropdownWithInUseKinds(): void
    {
        // Free text let typos through; adopt now picks from the catalogue plus custom kinds already on the roster.
        $html = $this->container['template']->render('Agents:agent/index', [
            'agents' => [], 'is_admin' => true, 'users' => [1 => 'admin'], 'custom_kinds' => ['githost-e2e'],
        ]);

        $this->assertStringContainsString('<label for="form-adopt-kind"', $html);
        $this->assertStringContainsString('<select name="kind" id="form-adopt-kind" required>', $html);
        $this->assertStringNotContainsString('<input type="text" name="kind"', $html);
        $this->assertMatchesRegularExpression('/id="form-adopt-kind".*<optgroup label="In use">\s*<option value="githost-e2e">githost-e2e<\/option>/s', $html);
        $this->assertSame(1, substr_count($html, '<optgroup label="In use">'), 'only the adopt dropdown lists custom kinds');
    }

    public function testIndexOffersCustomKindsOnlyToAdmins(): void
    {
        $t = new AgentTable($this->container);
        $t->insert(1, 50, 'githost-e2e');
        $t->insert(1, 51, 'claude');
        $vars = [];
        $this->container['template'] = $this->getMockBuilder(\Kanboard\Core\Template::class)
            ->setConstructorArgs([$this->container['helper']])->onlyMethods(['render'])->getMock();
        $this->container['template']->method('render')->willReturnCallback(function ($name, $v) use (&$vars) {
            if ($name === 'Agents:agent/index') { $vars = $v; }
            return '';
        });

        (new AgentController($this->container))->index();

        $this->assertSame(['githost-e2e'], $vars['custom_kinds']);
    }

    public function testIndexOffersTheCatalogueWithIconsAndADisableButton(): void
    {
        $html = $this->container['template']->render('Agents:agent/index', [
            'agents' => [['agent_user_id' => 7, 'owner_user_id' => 1, 'username' => 'admin.cursor', 'kind' => 'cursor', 'is_active' => 1]],
            'is_admin' => false, 'users' => [],
        ]);

        $this->assertStringContainsString('<label for="form-kind"', $html);
        $this->assertStringContainsString('<select name="kind" id="form-kind" required>', $html);
        $this->assertStringContainsString('<option value="antigravity">Antigravity</option>', $html);
        $this->assertStringContainsString('<option value="claude" selected>Claude Code</option>', $html);
        $this->assertMatchesRegularExpression('~id="form-kind" required>.*?</select>~s', $html);
        preg_match('~id="form-kind" required>.*?</select>~s', $html, $kindSelect);
        $this->assertSame(1, substr_count($kindSelect[0], ' selected>'));
        $this->assertStringContainsString('<optgroup label="Other">', $html);
        $this->assertStringNotContainsString('agents-directory', $html);
        $this->assertStringContainsString('<option value="t3-code">T3 Code</option>', $html);
        $this->assertStringContainsString('<optgroup label="Legacy">', $html);
        // The cursor row shows its successor, linked to the vendor, with the cached icon.
        $this->assertStringContainsString('href="https://grok.com/product/build" target="_blank" rel="noopener noreferrer">Grok Build</a>', $html);
        $this->assertMatchesRegularExpression('/<img class="agents-kind-icon" src="[^"]*(icon&amp;[^"]*kind=cursor|agents\/icon\/cursor)/', $html);
        $this->assertMatchesRegularExpression('/data-fallback="[^"]*cursor[^"]*monogram=1"/', $html);
        // Disable is a red button opening the confirm modal, not a direct link to the action.
        $this->assertMatchesRegularExpression('/<a href="[^"]*confirmDisable[^"]*" class="btn btn-red agents-disable js-modal-confirm"[^>]*><i class="fa fa-ban/', $html);
        $this->assertStringNotContainsString('action=disable', $html);
    }

    public function testConfirmDisableWarnsItIsNotReversible(): void
    {
        $uid = $this->container['userModel']->create(['username' => 'admin.claude']);
        (new AgentTable($this->container))->insert(1, $uid, 'claude');
        $this->container['request'] = new Request($this->container, [], ['agent_user_id' => $uid], [], [], []);
        $html = '';
        $this->container['response']->method('html')->willReturnCallback(function ($body) use (&$html) { $html = $body; });

        (new AgentController($this->container))->confirmDisable();

        $this->assertStringContainsString('This action is not reversible', $html);
        $this->assertStringContainsString('admin.claude', $html);
        $this->assertMatchesRegularExpression('/action=disable[^"]*agent_user_id='.$uid.'[^"]*csrf_token=|csrf_token=[^"]*action=disable/', html_entity_decode($html));
    }

    public function testConfirmDisableRefusesSomeoneElsesAgent(): void
    {
        $owner = $this->container['userModel']->create(['username' => 'bob']);
        $uid = $this->container['userModel']->create(['username' => 'bob.codex']);
        (new AgentTable($this->container))->insert($owner, $uid, 'codex');
        $_SESSION['user'] = $this->container['userModel']->getById($this->container['userModel']->create(['username' => 'eve']));
        $this->container['request'] = new Request($this->container, [], ['agent_user_id' => $uid], [], [], []);

        $this->expectException(AccessForbiddenException::class);
        (new AgentController($this->container))->confirmDisable();
    }

    private function disable(int $userId): void
    {
        $this->container['request'] = new Request($this->container, [], [
            'agent_user_id' => $userId, 'csrf_token' => $this->container['token']->getCSRFToken(),
        ], [], [], []);
        (new AgentController($this->container))->disable();
    }

    public function testDisableRefusesAPersonEvenForAnAdministrator(): void
    {
        $bob = $this->container['userModel']->create(['username' => 'bob']);
        $this->disable($bob);
        $this->assertSame(1, (int) $this->container['userModel']->getById($bob)['is_active']);
        $this->assertSame('Not allowed.', $this->container['flash']->getMessage('failure'));
    }

    public function testDisableReportsAFailedUpdate(): void
    {
        $uid = $this->container['userModel']->create(['username' => 'admin.claude']);
        (new AgentTable($this->container))->insert(1, $uid, 'claude');
        $users = $this->getMockBuilder(\Kanboard\Model\UserModel::class)
            ->setConstructorArgs([$this->container])->onlyMethods(['disable'])->getMock();
        $users->method('disable')->willReturn(false);
        unset($this->container['userModel']);
        $this->container['userModel'] = $users;
        $this->disable($uid);
        $this->assertSame('', $this->container['flash']->getMessage('success'));
        $this->assertSame('Unable to disable this agent.', $this->container['flash']->getMessage('failure'));
    }

    public function testAnAgentSignedInToTheWebCannotCreateAgents(): void
    {
        $uid = $this->container['userModel']->create(['username' => 'admin.claude']);
        (new AgentTable($this->container))->insert(1, $uid, 'claude');
        $_SESSION['user'] = $this->container['userModel']->getById($uid);
        $this->post(['csrf_token' => $this->container['token']->getCSRFToken(), 'kind' => 'codex', 'label' => '']);
        try {
            (new AgentController($this->container))->create();
            $this->fail('an agent became an owner');
        } catch (AccessForbiddenException) {
            $this->assertSame([], (new AgentTable($this->container))->getByOwner($uid));
        }
    }

    public function testIconFallsBackToAMonogramWithASandboxingPolicy(): void
    {
        // An uncatalogued kind is never fetched; it gets a generated badge served under a sandbox CSP.
        $this->container['request'] = new Request($this->container, [], ['kind' => 'my-bot'], [], [], []);
        $headers = [];
        $body = null;
        $r = $this->container['response'];
        $r->method('withHeader')->willReturnCallback(function ($k, $v) use (&$headers, $r) { $headers[$k] = $v; return $r; });
        $r->method('withBody')->willReturnCallback(function ($b) use (&$body, $r) { $body = $b; return $r; });
        $r->expects($this->once())->method('withContentType')->with('image/svg+xml');
        $r->expects($this->once())->method('send');

        (new AgentController($this->container))->icon();

        $this->assertStringContainsString('>MB</text>', $body);
        $this->assertStringContainsString('sandbox', $headers['Content-Security-Policy']);
        $this->assertSame('nosniff', $headers['X-Content-Type-Options']);
    }

    public function testMonogramParamSkipsTheFaviconForTheHarnessColour(): void
    {
        // The <img> error fallback: never touches the cache or network, draws the harness's own colour.
        $this->container['request'] = new Request($this->container, [], ['kind' => 'claude', 'monogram' => '1'], [], [], []);
        $body = null;
        $r = $this->container['response'];
        $r->method('withBody')->willReturnCallback(function ($b) use (&$body, $r) { $body = $b; return $r; });
        $r->expects($this->once())->method('withContentType')->with('image/svg+xml');

        (new AgentController($this->container))->icon();

        $this->assertStringContainsString('fill="#D97757"', $body);
        $this->assertStringContainsString('>CC</text>', $body);
    }

    public function testCreateRejectsAMissingCsrfToken(): void
    {
        $this->post(['kind' => 'codex']);

        $this->expectException(AccessForbiddenException::class);
        (new AgentController($this->container))->create();
    }
}
