<?php

require_once 'tests/units/Base.php';

use Kanboard\Core\Http\Request;
use Kanboard\Plugin\DependencyPlugin\Plugin;
use KanboardTests\units\Base;

class HarborTokensTest extends Base
{
    private const CSS = 'Assets/css/dependency.css';
    // These tokens are declared in Harbor v2.3.0's Assets/css/tokens.css.
    private const KIT_TOKENS = [
        'background',
        'border',
        'destructive',
        'destructive-foreground',
        'radius',
        'success',
    ];

    public function testOwnCssHexOnlyAsTokenFallbacks(): void
    {
        $tokensFile = PLUGINS_DIR . '/Harbor/Assets/css/tokens.css';
        if (is_readable($tokensFile)) {
            $tokens = self::stripComments(file_get_contents($tokensFile));
            foreach (self::KIT_TOKENS as $token) {
                $this->assertMatchesRegularExpression('/^\s*--' . $token . '\s*:/m', $tokens);
            }
        }

        $css = self::stripComments(file_get_contents(__DIR__ . '/../' . self::CSS));
        $outsideFallbacks = preg_replace(
            '~\bvar\(\s*--(?:' . implode('|', self::KIT_TOKENS) . ')\s*,[^()]*(?:\([^()]*\)[^()]*)*\)~',
            '',
            $css
        );
        $this->assertDoesNotMatchRegularExpression(
            '~#[0-9a-f]{3,8}\b|\b(?:rgba?|hsla?|oklch)\(~i',
            $outsideFallbacks,
            self::CSS
        );
        $this->assertDoesNotMatchRegularExpression('~\bvar\(\s*--[\w-]+\s*\)~', $css, self::CSS);
    }

    public function testSitewideStylesheetIsIntentional(): void
    {
        // Board cards and calendar events share this sheet with the task dependencies panel.
        unset($this->container['request']);
        $this->container['request'] = new Request(
            $this->container,
            ['REQUEST_METHOD' => 'GET'],
            ['controller' => 'DashboardController', 'action' => 'show'],
            [],
            [],
            []
        );
        $this->container['router']->dispatch();
        (new Plugin($this->container))->initialize();
        $this->assertStringContainsString(
            'plugins/DependencyPlugin/' . self::CSS,
            $this->container['helper']->hook->asset('css', 'template:layout:css')
        );

        $css = self::stripComments(file_get_contents(__DIR__ . '/../' . self::CSS));
        $this->assertLessThanOrEqual(1536, strlen($css));
        $allowed = [
            '.dep-badge',
            '.dep-blocked',
            '.dep-panel-section',
            '.dep-panel-section:last-child',
            '.dep-panel-section h4',
            '.dep-list',
            '.dep-list-item',
            '.dep-list-item:last-child',
            '.dep-status',
            '.dep-open',
            '.dep-done',
            '.dep-blk',
        ];
        preg_match_all('~([^{}]+)\{~', $css, $rules);
        foreach ($rules[1] as $group) {
            foreach (explode(',', $group) as $selector) {
                $this->assertContains(trim($selector), $allowed, 'Sitewide selector: ' . trim($selector));
            }
        }
    }

    private static function stripComments(string $css): string
    {
        return preg_replace('~/\*.*?\*/~s', '', $css);
    }
}
