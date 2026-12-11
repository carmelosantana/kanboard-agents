<?php
require_once 'tests/units/Base.php';

use Kanboard\Core\Http\Request;
use Kanboard\Plugin\Agents\Plugin;
use Kanboard\ServiceProvider\ApiProvider;
use KanboardTests\units\Base;

class HarborTokensTest extends Base
{
    private const ROOT = __DIR__.'/..';
    private const KIT_TOKENS = [];

    // Task 25 pins the existing translucent tints. Each stylesheet may use fewer of them over time.
    private const EXISTING_TINTS = [
        'badge.css' => [
            'rgba(229,62,62,.2)' => 1,
            'rgba(229,62,62,.32)' => 1,
        ],
        'wip.css' => [
            'rgba(127,127,127,.07)' => 1,
            'rgba(127,127,127,.08)' => 1,
            'rgba(127,127,127,.16)' => 1,
            'rgba(127,127,127,.18)' => 3,
            'rgba(127,127,127,.25)' => 1,
            'rgba(127,127,127,.4)' => 2,
            'rgba(128,90,213,.22)' => 1,
            'rgba(128,90,213,.8)' => 1,
            'rgba(214,158,46,.24)' => 1,
            'rgba(214,158,46,.25)' => 1,
            'rgba(214,158,46,.8)' => 2,
            'rgba(229,62,62,.22)' => 2,
            'rgba(229,62,62,.8)' => 2,
            'rgba(56,161,105,.25)' => 1,
            'rgba(66,133,244,.22)' => 1,
            'rgba(66,133,244,.8)' => 1,
        ],
    ];

    private static function stripComments(string $css): string
    {
        return preg_replace('~/\*.*?\*/~s', '', $css);
    }

    public function testOwnCssHexOnlyAsTokenFallbacks(): void
    {
        $harborTokens = PLUGINS_DIR.'/Harbor/Assets/css/tokens.css';
        if (is_readable($harborTokens)) {
            $tokensCss = self::stripComments(file_get_contents($harborTokens));
            foreach (self::KIT_TOKENS as $token) {
                $this->assertMatchesRegularExpression('~^\s*'.preg_quote($token, '~').'\s*:~m', $tokensCss);
            }
        }

        foreach (self::EXISTING_TINTS as $file => $allowed) {
            $css = self::stripComments(file_get_contents(self::ROOT.'/Assets/'.$file));
            $this->assertDoesNotMatchRegularExpression('~\bvar\(\s*--[\w-]+\s*\)~i', $css, $file);
            $css = preg_replace_callback(
                '~\bvar\(\s*(--[\w-]+)\s*,(?<fallback>(?:[^()]|\((?&fallback)\))*)\)~i',
                static fn (array $match): string => in_array($match[1], self::KIT_TOKENS, true) ? 'var()' : $match[0],
                $css
            );
            $this->assertDoesNotMatchRegularExpression('~#[0-9a-f]{3,8}\b~i', $css, $file);
            preg_match_all('~\b(?:rgba?|hsla?|oklch)\([^)]*\)~i', $css, $matches);
            foreach (array_count_values($matches[0]) as $literal => $count) {
                $this->assertLessThanOrEqual($allowed[$literal] ?? 0, $count, "$file: $literal");
            }
        }
    }

    public function testTemplatesHaveNoStaticStyle(): void
    {
        $templates = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::ROOT.'/Template'));
        foreach ($templates as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $template = file_get_contents($file->getPathname());
                $template = preg_replace('~\sstyle="--[\w-]+:\s*<\?=~i', '', $template);
                $this->assertDoesNotMatchRegularExpression('~\sstyle\s*=~i', $template, $file->getPathname());
            }
        }
    }

    public function testSitewideStylesheetIsIntentional(): void
    {
        $this->container['request'] = new Request(
            $this->container, ['REQUEST_METHOD' => 'GET'], ['controller' => 'DashboardController', 'action' => 'show'], [], [], []
        );
        $this->container['router']->dispatch();
        $this->container->register(new ApiProvider());
        (new Plugin($this->container))->initialize();

        // The header can show the WIP badge on any page, including core routes.
        $cssLinks = $this->container['helper']->hook->asset('css', 'template:layout:css');
        $this->assertStringContainsString('plugins/Agents/Assets/badge.css', $cssLinks);

        $css = file_get_contents(self::ROOT.'/Assets/badge.css');
        $this->assertLessThanOrEqual(1024, strlen($css));
        $rules = preg_replace('~@media\s*\([^)]*\)\s*\{~', '', self::stripComments($css));
        preg_match_all('~([^{}]+)\{~', $rules, $matches);
        $this->assertNotEmpty($matches[1]);
        foreach ($matches[1] as $selectorList) {
            foreach (explode(',', $selectorList) as $selector) {
                $this->assertContains(trim($selector), [
                    '.agents-wip-badge-bar', '.agents-wip-badge', '.agents-wip-badge:hover',
                    // The same badge inside Harbor's header status slot: a flag button with a count pill.
                    '.agents-wip-badge--header', '.agents-wip-badge--header:hover', '.agents-wip-badge--header .fa',
                    '.agents-wip-badge-count',
                ]);
            }
        }
    }

    public function testRecommendsHarbor230(): void
    {
        $manifest = json_decode(file_get_contents(self::ROOT.'/plugin.json'), true, flags: JSON_THROW_ON_ERROR);
        $recommended = array_column($manifest['recommends'] ?? [], 'min_version', 'plugin');
        $this->assertSame('2.3.0', $recommended['Harbor'] ?? null, 'Agents should recommend Harbor 2.3.0');
        $this->assertNotContains('Harbor', array_column($manifest['requires'] ?? [], 'plugin'));
    }
}
