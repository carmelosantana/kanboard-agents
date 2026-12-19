<?php
require_once 'tests/units/Base.php';

use Kanboard\Plugin\Agents\Model\AgentRoster;
use Kanboard\Plugin\Agents\Model\HarnessCatalog;
use Kanboard\Plugin\Agents\Plugin;
use KanboardTests\units\Base;

// The wave contract's description rules, checked against this plugin's own manifest.
class McpManifestTest extends Base
{
    private function manifest(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../mcp-tools.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function tool(string $name): array
    {
        return array_column($this->manifest()['tools'], null, 'name')[$name];
    }

    public function testTheManifestMatchesThePlugin(): void
    {
        $manifest = $this->manifest();
        $plugin = json_decode(file_get_contents(__DIR__.'/../plugin.json'), true);
        $this->assertSame('Agents', $manifest['plugin']);
        $this->assertSame($plugin['version'], $manifest['version']);
        $this->assertSame('0.7.0', array_column($plugin['recommends'], 'min_version', 'plugin')['McpServer']);
        $this->assertSame(['agent_roster', 'agent_create', 'agent_disable', 'wip_fix'], array_column($manifest['tools'], 'name'));
        $handlers = (new Plugin($this->container))->getMcpHandlers();
        $named = [];
        foreach ($manifest['tools'] as $tool) {
            foreach ($tool['actions'] as $action) {
                $this->assertInstanceOf(\Closure::class, $handlers[$action['handler']] ?? null, $action['handler']);
                $named[] = $action['handler'];
            }
        }
        $this->assertSame([], array_diff(array_keys($handlers), $named), 'a handler no tool uses');
    }

    public function testTheDescriptionsFitTheBudget(): void
    {
        foreach ($this->manifest()['tools'] as $tool) {
            $name = $tool['name'];
            $text = $tool['description'];
            $this->assertLessThanOrEqual(32, strlen($name), $name);
            $this->assertMatchesRegularExpression('/^[^_\n]{1,64}$/', $tool['title'], $name);
            $this->assertStringContainsString(' ', $tool['title'], $name);
            $this->assertGreaterThanOrEqual(200, strlen($text), $name);
            $this->assertLessThanOrEqual(600, strlen($text), $name);
            $sentences = preg_split('/(?<=[.])\s+/', $text);
            $this->assertGreaterThanOrEqual(2, count($sentences), $name);
            $this->assertLessThanOrEqual(5, count($sentences), $name);
            $this->assertLessThan(250, strlen($sentences[0]), $name);
            $this->assertStringContainsString('Agents', $text, $name.' names its plugin');
            $this->assertLessThanOrEqual(8, count($tool['actions']), $name);
            foreach ($tool['actions'] as $action) {
                foreach (explode('_', $action['name']) as $word) {
                    $this->assertStringContainsStringIgnoringCase($word, $text, $name.' says what '.$action['name'].' does');
                }
                foreach (array_merge($action['params']['required'], $action['params']['optional']) as $argument) {
                    $this->assertArrayHasKey($argument, $tool['argumentSchemas'], $name);
                }
            }
            foreach ($tool['argumentSchemas'] as $argument => $schema) {
                $this->assertLessThanOrEqual(160, strlen($schema['description'] ?? ''), $name.'.'.$argument);
            }
            // McpServer adds an action enum, "Used by" text and confirm; the live check measures the published size.
            $this->assertLessThan(4000, strlen(json_encode($tool['argumentSchemas'])), $name);
        }
    }

    public function testReadsAndIrreversibleActionsAreMarked(): void
    {
        $roster = $this->tool('agent_roster');
        $this->assertTrue($roster['readTokens']);
        $this->assertTrue($roster['annotations']['readOnlyHint']);
        $this->assertSame(AgentRoster::MAX_LIMIT, $roster['argumentSchemas']['limit']['maximum']);
        $disable = $this->tool('agent_disable');
        $this->assertTrue($disable['annotations']['destructiveHint']);
        $this->assertSame('username', $disable['confirm']);
        foreach (['agent_create', 'agent_disable', 'wip_fix'] as $name) {
            $this->assertFalse($this->tool($name)['annotations']['readOnlyHint']);
            $this->assertArrayNotHasKey('readTokens', $this->tool($name));
        }
    }

    public function testTheKindListIsTheHarnessCatalogue(): void
    {
        $this->assertSame(array_keys(HarnessCatalog::all()), $this->tool('agent_create')['argumentSchemas']['kind']['enum']);
    }
}
