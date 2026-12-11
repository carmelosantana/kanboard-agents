<?php
require_once 'tests/units/Base.php';
use KanboardTests\units\Base;
use Kanboard\Plugin\Agents\Model\HarnessCatalog;
use PHPUnit\Framework\Attributes\DataProvider;

class HarnessCatalogTest extends Base
{
    public function testExistingKindsStayCatalogued(): void
    {
        // Rows created before the catalogue used these slugs; they must keep resolving.
        foreach (['claude', 'codex', 'ollama'] as $kind) {
            $this->assertSame($kind, HarnessCatalog::get($kind)['kind']);
        }
    }

    public function testEverySlugIsAValidKindAndEveryIconIsHttps(): void
    {
        foreach (HarnessCatalog::all() as $kind => $h) {
            $this->assertMatchesRegularExpression('/^[a-z0-9-]{1,32}$/', $kind);
            $this->assertStringStartsWith('https://', $h['url']);
            $this->assertStringStartsWith('https://', $h['icon']);
            $this->assertArrayHasKey($h['status'], HarnessCatalog::STATUS_GROUPS);
        }
    }

    public function testAntigravityAndT3CodeAreOffered(): void
    {
        $offered = array_merge(...array_values(HarnessCatalog::options()));
        $this->assertArrayHasKey('antigravity', $offered);
        $this->assertArrayHasKey('t3-code', $offered);
        $this->assertArrayNotHasKey('cursor', $offered, 'cursor is an alias of grok-build, not its own entry');
    }

    /**
     * @dataProvider aliases
     */
    #[DataProvider('aliases')]
    public function testRenamedProductsResolveToTheirSuccessor(string $old, string $new): void
    {
        $this->assertSame($new, HarnessCatalog::get($old)['kind']);
    }

    public static function aliases(): array
    {
        return [['cursor', 'grok-build'], ['windsurf', 'devin'], ['claude-code', 'claude'], ['gemini', 'gemini-cli']];
    }

    public function testOptionsAreGroupedAndSortedByName(): void
    {
        $groups = HarnessCatalog::options();
        $this->assertSame(['Coding agents', 'Other', 'Legacy'], array_keys($groups));
        foreach ($groups as $names) {
            $sorted = array_values($names);
            usort($sorted, 'strcasecmp');
            $this->assertSame($sorted, array_values($names));
        }
        $this->assertSame('Amp', reset($groups['Coding agents']));
    }

    public function testEveryHarnessHasAColourAndItsMonogramUsesIt(): void
    {
        foreach (HarnessCatalog::all() as $kind => $h) {
            $this->assertMatchesRegularExpression('/^#[0-9A-F]{6}$/', $h['color'], $kind);
        }
        $this->assertStringContainsString('fill="#D97757"', HarnessCatalog::monogram('claude'));
        $this->assertStringContainsString('fill="hsl(', HarnessCatalog::monogram('my-bot'));
    }

    public function testUnknownKindKeepsItsRawLabel(): void
    {
        $this->assertNull(HarnessCatalog::get('my-bot'));
        $this->assertSame('my-bot', HarnessCatalog::label('my-bot'));
    }

    public function testMonogramUsesOnlySafeLetters(): void
    {
        $this->assertStringContainsString('>CC</text>', HarnessCatalog::monogram('claude'));
        $this->assertStringContainsString('>MB</text>', HarnessCatalog::monogram('my-bot'));
        $this->assertDoesNotMatchRegularExpression('/<text[^>]*>[^<]*[^A-Z0-9?<][^<]*</', HarnessCatalog::monogram('a<b>-"x'));
    }
}
