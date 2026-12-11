<?php
namespace Kanboard\Plugin\Agents\Model;

use Pimple\Container;

// Fetches a catalogued harness's favicon once and keeps it on disk, so the agent list shows each vendor's own mark
// without hot-linking. Only the URL HarnessCatalog names for a kind is ever fetched: HTTPS only, redirects never
// followed (a compromised vendor can't bounce us to an internal address), and the download stops at MAX_BYTES + 1
// rather than buffering whatever is sent. A body must sniff as an image; a failed fetch leaves a .miss marker so a
// dead site is retried daily, not on every page. One lock per kind keeps concurrent cold requests to one fetch.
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
        $this->fetch = $fetch ?? [self::class, 'download'];
    }

    /** @return array{body:string,mime:string}|null null when the kind is not catalogued or no icon could be had. */
    public function get(string $kind): ?array
    {
        $h = HarnessCatalog::get($kind);
        if ($h === null) {
            return null;
        }
        $slug = $h['kind'];
        if (($hit = $this->cached($slug)) !== null) {
            return $hit;
        }
        // No cache dir means no lock and no record of a miss: skip the fetch rather than refetch on every request.
        if (! $this->ensureDir() || ! ($lock = @fopen($this->path($slug, 'lock'), 'c'))) {
            return null;
        }
        try {
            flock($lock, LOCK_EX);
            // Another worker may have fetched it while this one waited for the lock.
            return $this->cached($slug) ?? $this->refresh($slug, $h['icon']);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** GET an image over HTTPS: no redirects, no body past MAX_BYTES. Throws on anything but a complete 200. */
    public static function download(string $url, bool $httpsOnly = true): string
    {
        if (! function_exists('curl_init')) {
            throw new \RuntimeException('cURL is not available');
        }
        $proto = $httpsOnly ? CURLPROTO_HTTPS : (CURLPROTO_HTTPS | CURLPROTO_HTTP);
        $body = '';
        $tooBig = false;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_PROTOCOLS      => $proto,
            CURLOPT_REDIR_PROTOCOLS => $proto,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXFILESIZE    => self::MAX_BYTES,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => defined('HTTP_TIMEOUT') ? HTTP_TIMEOUT : 10,
            CURLOPT_USERAGENT      => 'Kanboard Agents plugin',
            CURLOPT_HTTPHEADER     => ['Accept: image/*'],
            CURLOPT_WRITEFUNCTION  => function ($ch, string $chunk) use (&$body, &$tooBig): int {
                if (strlen($body) + strlen($chunk) > self::MAX_BYTES) {
                    $tooBig = true;
                    return 0; // anything but strlen($chunk) aborts the transfer
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        if (defined('HTTP_PROXY_HOSTNAME') && HTTP_PROXY_HOSTNAME) {
            curl_setopt($ch, CURLOPT_PROXY, HTTP_PROXY_HOSTNAME);
            curl_setopt($ch, CURLOPT_PROXYPORT, HTTP_PROXY_PORT);
            if (defined('HTTP_PROXY_USERNAME') && HTTP_PROXY_USERNAME) {
                curl_setopt($ch, CURLOPT_PROXYUSERPWD, HTTP_PROXY_USERNAME.':'.HTTP_PROXY_PASSWORD);
            }
        }
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        unset($ch); // curl_close() is deprecated in PHP 8.5; dropping the handle frees it.
        if ($tooBig) {
            throw new \RuntimeException('Icon is larger than '.self::MAX_BYTES.' bytes');
        }
        if ($ok === false || $status !== 200) {
            throw new \RuntimeException('Icon fetch failed: HTTP '.$status.($error !== '' ? ' ('.$error.')' : ''));
        }
        return $body;
    }

    private function cached(string $slug): ?array
    {
        foreach (self::EXT as $mime => $ext) {
            $file = $this->path($slug, $ext);
            if (is_file($file) && time() - filemtime($file) < self::HIT_TTL) {
                return ['body' => (string) file_get_contents($file), 'mime' => $mime];
            }
        }
        return null;
    }

    private function refresh(string $slug, string $url): ?array
    {
        $miss = $this->path($slug, 'miss');
        if (is_file($miss) && time() - filemtime($miss) < self::MISS_TTL) {
            return null;
        }
        try {
            $body = ($this->fetch)($url);
        } catch (\Throwable $e) {
            $body = '';
        }
        $mime = strlen($body) <= self::MAX_BYTES ? self::sniff($body) : null;
        foreach (self::EXT as $ext) {
            @unlink($this->path($slug, $ext));
        }
        if ($mime === null) {
            @touch($miss);
            return null;
        }
        @unlink($miss);
        // Write aside then rename, so a reader never sees half a file.
        $tmp = $this->path($slug, 'tmp');
        if (@file_put_contents($tmp, $body) === strlen($body)) {
            @rename($tmp, $this->path($slug, self::EXT[$mime]));
        } else {
            @unlink($tmp);
        }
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
