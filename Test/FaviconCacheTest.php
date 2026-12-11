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

    public function testConcurrentColdRequestsShareOneFetch(): void
    {
        // The lock is re-checked after it is taken: a second cache whose fetch would fail still gets the first's icon.
        $this->cache(self::PNG)->get('zed');
        $this->assertSame(['body' => self::PNG, 'mime' => 'image/png'], $this->cache('<html>')->get('zed'));
        $this->assertCount(1, $this->fetched);
        $this->assertFileDoesNotExist($this->dir.'/zed.tmp');
    }

    public function testNoCacheDirMeansNoFetch(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'agents');
        $c = new FaviconCache($this->container, $file.'/sub', function (string $url): string { $this->fetched[] = $url; return self::PNG; });
        $this->assertNull($c->get('claude'));
        $this->assertSame([], $this->fetched);
        unlink($file);
    }

    public function testDownloadRefusesPlainHttp(): void
    {
        $this->expectException(\RuntimeException::class);
        FaviconCache::download($this->server().'/icon.png');
    }

    public function testDownloadFetchesAnImage(): void
    {
        $this->assertSame("\x89PNG\r\n\x1a\nok", FaviconCache::download($this->server().'/icon.png', false));
    }

    /**
     * @dataProvider refusedPaths
     */
    #[DataProvider('refusedPaths')]
    public function testDownloadRefuses(string $path, string $why): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches($why);
        FaviconCache::download($this->server().$path, false);
    }

    public static function refusedPaths(): array
    {
        return [
            'redirect is not followed'     => ['/redirect', '/HTTP 302/'],
            'streamed body past the cap'   => ['/huge', '/larger than|maximum (allowed )?file size/i'],
            'declared length past the cap' => ['/huge-declared', '/larger than|maximum (allowed )?file size/i'],
            'not found'                    => ['/missing', '/HTTP 404/'],
        ];
    }

    private static $server;
    private static string $base = '';

    private function server(): string
    {
        if (self::$server === null) {
            $port = 18000 + random_int(0, 999);
            self::$server = proc_open(
                [PHP_BINARY, '-S', '127.0.0.1:'.$port, __DIR__.'/fixtures/favicon-server.php'],
                [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                $pipes
            );
            self::$base = 'http://127.0.0.1:'.$port;
            register_shutdown_function(fn () => proc_terminate(self::$server));
            for ($i = 0; $i < 50 && ! @fsockopen('127.0.0.1', $port); $i++) {
                usleep(100000);
            }
        }
        return self::$base;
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
