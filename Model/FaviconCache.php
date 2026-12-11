<?php
namespace Kanboard\Plugin\Agents\Model;

use Pimple\Container;

// Fetches a catalogued harness's favicon once and keeps it on disk, so the agent list shows each vendor's own mark
// without hot-linking. Only the URL HarnessCatalog names for a kind is ever fetched. A body must sniff as an image
// and fit in MAX_BYTES; a failed fetch leaves a .miss marker so a dead site is retried daily, not on every page.
class FaviconCache
{
    public const MAX_BYTES = 262144;
    public const HIT_TTL   = 2592000; // 30 days
    public const MISS_TTL  = 86400;

    private const EXT = ['image/png' => 'png', 'image/x-icon' => 'ico', 'image/gif' => 'gif', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/svg+xml' => 'svg'];

    private Container $container;
    private string $dir;
    /** @var callable(string): string */
    private $fetch;

    public function __construct(Container $container, ?string $dir = null, ?callable $fetch = null)
    {
        $this->container = $container;
        $this->dir = $dir ?? DATA_DIR.DIRECTORY_SEPARATOR.'agents-favicons';
        $this->fetch = $fetch ?? function (string $url): string {
            return (string) $this->container['httpClient']->get($url, ['Accept: image/*'], true);
        };
    }

    /** @return array{body:string,mime:string}|null null when the kind is not catalogued or no icon could be had. */
    public function get(string $kind): ?array
    {
        $h = HarnessCatalog::get($kind);
        if ($h === null) {
            return null;
        }
        $slug = $h['kind'];

        foreach (self::EXT as $mime => $ext) {
            $file = $this->path($slug, $ext);
            if (is_file($file) && time() - filemtime($file) < self::HIT_TTL) {
                return ['body' => (string) file_get_contents($file), 'mime' => $mime];
            }
        }
        $miss = $this->path($slug, 'miss');
        if (is_file($miss) && time() - filemtime($miss) < self::MISS_TTL) {
            return null;
        }

        try {
            $body = ($this->fetch)($h['icon']);
        } catch (\Throwable $e) {
            $body = '';
        }
        $mime = strlen($body) <= self::MAX_BYTES ? self::sniff($body) : null;
        if (! $this->ensureDir()) {
            return $mime === null ? null : ['body' => $body, 'mime' => $mime];
        }
        foreach (self::EXT as $ext) {
            @unlink($this->path($slug, $ext));
        }
        if ($mime === null) {
            @touch($miss);
            return null;
        }
        @unlink($miss);
        @file_put_contents($this->path($slug, self::EXT[$mime]), $body, LOCK_EX);
        return ['body' => $body, 'mime' => $mime];
    }

    /** The image type a body really is, by its leading bytes; null for anything else (an HTML error page, say). */
    public static function sniff(string $body): ?string
    {
        if ($body === '') {
            return null;
        }
        if (str_starts_with($body, "\x89PNG\r\n\x1a\n")) {
            return 'image/png';
        }
        if (str_starts_with($body, "\x00\x00\x01\x00")) {
            return 'image/x-icon';
        }
        if (str_starts_with($body, 'GIF87a') || str_starts_with($body, 'GIF89a')) {
            return 'image/gif';
        }
        if (str_starts_with($body, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }
        if (str_starts_with($body, 'RIFF') && substr($body, 8, 4) === 'WEBP') {
            return 'image/webp';
        }
        // SVG is served under a sandboxing CSP and only ever drawn through <img>; still refuse active content.
        $head = ltrim(substr($body, 0, 1024));
        if (preg_match('/^(<\?xml[^>]*>\s*)?(<!--.*?-->\s*)*<svg[\s>]/s', $head)
            && ! preg_match('/<script|<foreignObject|<!ENTITY|\son[a-z]+\s*=|javascript:/i', $body)) {
            return 'image/svg+xml';
        }
        return null;
    }

    private function path(string $slug, string $ext): string
    {
        return $this->dir.DIRECTORY_SEPARATOR.$slug.'.'.$ext;
    }

    private function ensureDir(): bool
    {
        return is_dir($this->dir) || @mkdir($this->dir, 0755, true) || is_dir($this->dir);
    }
}
