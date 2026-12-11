<?php
namespace Kanboard\Plugin\Agents\Model;

// The coding-agent harnesses an agent "kind" can name. Each entry links back to the vendor's site and names the
// one favicon URL FaviconCache may fetch for it: the URLs are fixed here, never taken from a request.
// Status: current = confirmed maintained (Dec 2026); community = listed, not re-verified; legacy = still works,
// superseded. Colour is the harness's own accent, used for its monogram when no icon shows. Kinds outside the catalogue (adopted with free text) still work; they just get a monogram.
final class HarnessCatalog
{
    public const STATUS_GROUPS = ['current' => 'Coding agents', 'community' => 'Other', 'legacy' => 'Legacy'];

    private const HARNESSES = [
        'claude'         => ['Claude Code', 'Anthropic', 'https://claude.com/product/claude-code', 'https://claude.com/icon.png', 'current', '#D97757'],
        'codex'          => ['Codex', 'OpenAI', 'https://openai.com/codex/', 'https://openai.com/favicon.ico', 'current', '#10A37F'],
        'antigravity'    => ['Antigravity', 'Google', 'https://antigravity.google/', 'https://antigravity.google/favicon.ico', 'current', '#4285F4'],
        'grok-build'     => ['Grok Build', 'SpaceX Super Intelligence', 'https://grok.com/product/build', 'https://grok.com/grok-marketing-site/favicon.ico', 'current', '#3A3A3A'],
        'github-copilot' => ['GitHub Copilot', 'GitHub', 'https://github.com/features/copilot', 'https://github.githubassets.com/favicons/favicon.png', 'current', '#8957E5'],
        'amp'            => ['Amp', 'Amp', 'https://ampcode.com/', 'https://ampcode.com/app-icon.png', 'current', '#E5484D'],
        'opencode'       => ['OpenCode', 'OpenCode', 'https://opencode.ai/', 'https://opencode.ai/favicon-96x96-v3.png', 'current', '#4B4646'],
        'droid'          => ['Droid', 'Factory', 'https://factory.ai/', 'https://factory.com/favicon.ico', 'current', '#EE6018'],
        'qwen-code'      => ['Qwen Code', 'Alibaba Qwen', 'https://qwenlm.github.io/qwen-code-docs/', 'https://qwenlm.github.io/qwen-code-docs/favicon.png', 'current', '#615CED'],
        'kiro'           => ['Kiro', 'AWS', 'https://kiro.dev/', 'https://kiro.dev/favicon.ico', 'current', '#7B3FE4'],
        'pi'             => ['Pi', 'Pi', 'https://pi.dev/', 'https://pi.dev/favicon.svg', 'current', '#2F2F2F'],
        't3-code'        => ['T3 Code', 'T3 Tools', 'https://t3.codes/', 'https://t3.codes/favicon-32x32.png', 'current', '#D94F8A'],
        'devin'          => ['Devin', 'Cognition', 'https://devin.ai/', 'https://devin.ai/icon.png', 'current', '#2C6BED'],
        'roomote'        => ['Roomote', 'Roo Code Inc.', 'https://roomote.dev/', 'https://roomote.dev/favicon-32x32.png', 'current', '#C2D82A'],
        'ollama'         => ['Ollama', 'Ollama', 'https://ollama.com/', 'https://ollama.com/public/icon-64x64.png', 'current', '#4A4A4A'],
        'cline'          => ['Cline', 'Cline', 'https://cline.bot/', 'https://cline.bot/assets/branding/favicons/favicon-256x256.png', 'community', '#5A5A5A'],
        'kilo-code'      => ['Kilo Code', 'Kilo', 'https://kilo.ai/', 'https://kilo.ai/favicon/apple-touch-icon.png', 'community', '#B8A31F'],
        'aider'          => ['Aider', 'Aider', 'https://aider.chat/', 'https://aider.chat/assets/icons/favicon-32x32.png', 'community', '#14B014'],
        'goose'          => ['Goose', 'Block', 'https://block.github.io/goose/', 'https://avatars.githubusercontent.com/u/185116535?s=64&v=4', 'community', '#2B2B2B'],
        'zed'            => ['Zed', 'Zed Industries', 'https://zed.dev/', 'https://zed.dev/favicon_black_32.png', 'community', '#084CCF'],
        'warp'           => ['Warp', 'Warp', 'https://www.warp.dev/', 'https://www.warp.dev/favicon-96x96.png', 'community', '#01A4FF'],
        'crush'          => ['Crush', 'Charm', 'https://github.com/charmbracelet/crush', 'https://avatars.githubusercontent.com/u/57376114?s=64&v=4', 'community', '#6B50FF'],
        'gemini-cli'     => ['Gemini CLI', 'Google', 'https://geminicli.com/', 'https://geminicli.com/icon.png', 'legacy', '#1A73E8'],
    ];

    // Renamed products: an old kind still shows its successor's name, link and icon.
    private const ALIASES = [
        'claude-code' => 'claude',
        'cursor'      => 'grok-build',
        'windsurf'    => 'devin',
        'copilot'     => 'github-copilot',
        'factory'     => 'droid',
        't3'          => 't3-code',
        'gemini'      => 'gemini-cli',
    ];

    public const DEFAULT_KIND = 'claude';

    /** @return array{kind:string,name:string,vendor:string,url:string,icon:string,status:string,color:string}|null */
    public static function get(string $kind): ?array
    {
        $kind = self::ALIASES[$kind] ?? $kind;
        if (! isset(self::HARNESSES[$kind])) {
            return null;
        }
        [$name, $vendor, $url, $icon, $status, $color] = self::HARNESSES[$kind];
        return ['kind' => $kind, 'name' => $name, 'vendor' => $vendor, 'url' => $url, 'icon' => $icon, 'status' => $status, 'color' => $color];
    }

    /** @return array<string, array{kind:string,name:string,vendor:string,url:string,icon:string,status:string}> */
    public static function all(): array
    {
        $out = [];
        foreach (array_keys(self::HARNESSES) as $kind) {
            $out[$kind] = self::get($kind);
        }
        return $out;
    }

    /** Dropdown options grouped by status, A to Z by name within each: [group label => [kind => name]]. */
    public static function options(): array
    {
        $groups = [];
        foreach (array_keys(self::STATUS_GROUPS) as $status) {
            $kinds = array_filter(self::all(), fn ($h) => $h['status'] === $status);
            $names = array_column($kinds, 'name', 'kind');
            uasort($names, 'strcasecmp');
            if ($names) {
                $groups[t(self::STATUS_GROUPS[$status])] = $names;
            }
        }
        return $groups;
    }

    /** A two-letter badge for a kind with no fetched icon. Letters are [A-Z0-9] only, so the SVG needs no escaping. */
    public static function monogram(string $kind): string
    {
        $words = preg_split('/[\s\-_.]+/', self::label($kind), -1, PREG_SPLIT_NO_EMPTY) ?: ['?'];
        $letters = count($words) > 1 ? $words[0][0].$words[1][0] : substr($words[0], 0, 2);
        $letters = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $letters)) ?: '?';
        $fill = self::get($kind)['color'] ?? 'hsl('.(crc32($kind) % 360).',45%,42%)';
        return '<svg xmlns="http://www.w3.org/2000/svg" width="32" height="32" viewBox="0 0 32 32">'
            .'<rect width="32" height="32" rx="7" fill="'.$fill.'"/>'
            .'<text x="16" y="21" text-anchor="middle" font-family="sans-serif" font-size="14" font-weight="700" fill="#fff">'
            .$letters.'</text></svg>';
    }

    /** Display name for any kind: the catalogue name, or the raw kind for one outside it. */
    public static function label(string $kind): string
    {
        return self::get($kind)['name'] ?? $kind;
    }
}
