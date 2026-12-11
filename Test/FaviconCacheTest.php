<?php
require_once 'tests/units/Base.php';
use KanboardTests\units\Base;
use Kanboard\Plugin\Agents\Model\FaviconCache;
use PHPUnit\Framework\Attributes\DataProvider;

class FaviconCacheTest extends Base
{
    private const PNG = "\x89PNG\r\n\x1a\nrest-of-png";

    private string $dir;
    private array $fetched = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/agents-favicons-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $f) {
            unlink($f);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function cache(string $body): FaviconCache
    {
        return new FaviconCache($this->container, $this->dir, function (string $url) use ($body): string {
            $this->fetched[] = $url;
            return $body;
        });
    }

    public function testFetchesTheCataloguedUrlOnceThenServesFromDisk(): void
    {
        $this->assertSame(['body' => self::PNG, 'mime' => 'image/png'], $this->cache(self::PNG)->get('claude'));
        $this->assertSame(['body' => self::PNG, 'mime' => 'image/png'], $this->cache('unused')->get('claude'));
        $this->assertSame(['https://claude.com/icon.png'], $this->fetched);
    }

    public function testAnAliasSharesItsSuccessorsIcon(): void
    {
        $this->cache(self::PNG)->get('cursor');
        $this->assertSame(['https://grok.com/grok-marketing-site/favicon.ico'], $this->fetched);
        $this->assertFileExists($this->dir.'/grok-build.png');
    }

    public function testAnUncataloguedKindIsNeverFetched(): void
    {
        $this->assertNull($this->cache(self::PNG)->get('evil-example-com'));
        $this->assertSame([], $this->fetched);
    }

    public function testAFailedFetchIsRememberedAsAMiss(): void
    {
        $this->assertNull($this->cache('<html>404</html>')->get('codex'));
        $this->assertNull($this->cache(self::PNG)->get('codex'));
        $this->assertCount(1, $this->fetched, 'a fresh miss is not retried');
    }

    public function testAThrowingFetchIsAMiss(): void
    {
        $c = new FaviconCache($this->container, $this->dir, function (): string { throw new \RuntimeException('down'); });
        $this->assertNull($c->get('kiro'));
        $this->assertFileExists($this->dir.'/kiro.miss');
    }

    public function testAnOversizedBodyIsRefused(): void
    {
        $this->assertNull($this->cache(self::PNG.str_repeat('x', FaviconCache::MAX_BYTES))->get('amp'));
    }

    /**
     * @dataProvider bodies
     */
    #[DataProvider('bodies')]
    public function testSniff(string $body, ?string $mime): void
    {
        $this->assertSame($mime, FaviconCache::sniff($body));
    }

    public static function bodies(): array
    {
        return [
            'png'           => [self::PNG, 'image/png'],
            'ico'           => ["\x00\x00\x01\x00\x01", 'image/x-icon'],
            'svg'           => ['<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0"/></svg>', 'image/svg+xml'],
            'svg + script'  => ['<svg><script>alert(1)</script></svg>', null],
            'svg + onload'  => ['<svg onload="alert(1)"></svg>', null],
            'svg + entity'  => ['<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY x "y">]><svg></svg>', null],
            'html'          => ['<!doctype html><title>Not found</title>', null],
            'empty'         => ['', null],
        ];
    }
}
