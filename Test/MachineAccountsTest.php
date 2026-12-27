<?php
require_once 'tests/units/Base.php';

use KanboardTests\units\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Agents\Model\AgentTable;
use Kanboard\Plugin\Agents\Model\AgentTokens;
use Kanboard\Plugin\Agents\Plugin;

// McpServer asks this on every call made with a machine key. No browser session exists then.
class MachineAccountsTest extends Base
{
    private Plugin $plugin;
    private int $owner;
    private int $codex;
    private int $claude;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        $pdo = $this->container['db']->getConnection();
        foreach ([1, 4, 5, 6] as $version) {
            ('\Kanboard\Plugin\Agents\Schema\version_'.$version)($pdo);
        }
        $this->plugin = new Plugin($this->container);
        $this->owner = $this->user('alice');
        $this->codex = $this->user('alice.codex');
        $this->claude = $this->user('alice.claude');
        $table = new AgentTable($this->container);
        $table->insert($this->owner, $this->codex, 'codex', provisioned: true);
        $table->insert($this->owner, $this->claude, 'claude', provisioned: true);
    }

    public function testAnOwnerMayUseTheirOwnApprovedAgents(): void
    {
        $this->assertSame([$this->claude => 'alice.claude', $this->codex => 'alice.codex'], $this->plugin->getMachineKeyAccounts($this->owner));
        $this->assertSame([$this->codex => 'alice.codex'], $this->plugin->getMachineKeyAccounts($this->owner, $this->codex));
        $this->assertSame([], $this->plugin->getMachineKeyAccounts($this->owner, $this->owner));
        $this->assertSame([], $this->plugin->getMachineKeyAccounts($this->user('bob')));
        $this->assertSame([], $this->plugin->getMachineKeyAccounts(0));
    }

    public function testAnAgentIsRefusedOnceItChanges(): void
    {
        foreach ([['is_active' => 0], ['role' => Role::APP_ADMIN]] as $change) {
            $before = $this->container['db']->table('users')->eq('id', $this->codex)->findOne();
            $this->container['db']->table('users')->eq('id', $this->codex)->update($change);
            $this->assertSame([], $this->plugin->getMachineKeyAccounts($this->owner, $this->codex), json_encode($change));
            $this->container['db']->table('users')->eq('id', $this->codex)->update(array_intersect_key($before, $change));
        }
        // The approval names the role, so a manager needs a new one.
        $this->container['db']->table('users')->eq('id', $this->codex)->update(['role' => Role::APP_MANAGER]);
        $this->assertSame([], $this->plugin->getMachineKeyAccounts($this->owner, $this->codex));
        $this->agent($this->codex, ['mcp_owner_grant' => AgentTokens::grant($this->owner, Role::APP_MANAGER)]);
        $this->assertSame([$this->codex], array_keys($this->plugin->getMachineKeyAccounts($this->owner, $this->codex)));
        $this->agent($this->codex, ['mcp_owner_grant' => '']);
        $this->assertSame([], $this->plugin->getMachineKeyAccounts($this->owner, $this->codex));
        $this->agent($this->codex, ['owner_user_id' => $this->user('bob')]);
        $this->assertSame([], $this->plugin->getMachineKeyAccounts($this->owner, $this->codex));
    }

    public function testTheOwnerMustBeAnActivePerson(): void
    {
        $users = $this->container['db']->table('users');
        $users->eq('id', $this->owner)->update(['is_active' => 0]);
        $this->assertSame([], $this->plugin->getMachineKeyAccounts($this->owner));
        $this->container['db']->table('users')->eq('id', $this->owner)->update(['is_active' => 1]);
        (new AgentTable($this->container))->insert(1, $this->owner, 'codex');
        $this->assertSame([], $this->plugin->getMachineKeyAccounts($this->owner));
    }

    public function testAnAdministratorNeedsNoApprovalForTheirOwnAgentsAndGetsNobodyElses(): void
    {
        $this->assertSame([], $this->plugin->getMachineKeyAccounts(1));
        $mine = $this->user('admin.codex');
        (new AgentTable($this->container))->insert(1, $mine, 'codex');
        $this->assertSame([$mine => 'admin.codex'], $this->plugin->getMachineKeyAccounts(1));
        $this->assertSame([], $this->plugin->getMachineKeyAccounts(1, $this->codex));
    }

    private function user(string $name): int
    {
        return (int) $this->container['userModel']->create(['username' => $name, 'role' => Role::APP_USER]);
    }

    private function agent(int $id, array $values): void
    {
        $this->container['db']->table('agents')->eq('agent_user_id', $id)->update($values);
    }
}
