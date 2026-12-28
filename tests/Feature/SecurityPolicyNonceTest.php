<?php

namespace Tests\Feature;

use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A strict script-src policy only works if every executable inline script tag
 * carries the same nonce as the response header. This catches a missed tag in
 * our own views or in a framework bootstrap before it reaches a browser.
 */
class SecurityPolicyNonceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('app'));
    }

    #[Test]
    public function the_login_page_signs_every_executable_inline_script_with_the_response_nonce(): void
    {
        $response = $this->get('/app/login');
        $response->assertOk();

        $this->assertInlineScriptsUseResponseNonce((string) $response->getContent(), (string) $response->headers->get('Content-Security-Policy'));
    }

    #[Test]
    public function the_trust_center_page_signs_every_executable_inline_script_with_the_response_nonce(): void
    {
        $response = $this->get('/trust');
        $response->assertOk();

        $this->assertInlineScriptsUseResponseNonce(
            (string) $response->getContent(),
            (string) $response->headers->get('Content-Security-Policy'),
            requireInlineScript: false,
        );
    }

    protected function assertInlineScriptsUseResponseNonce(string $html, string $csp, bool $requireInlineScript = true): void
    {
        $this->assertMatchesRegularExpression("/script-src 'self' 'nonce-([A-Za-z0-9]{40})'/", $csp);
        preg_match("/script-src 'self' 'nonce-([^']+)'/", $csp, $matches);
        $nonce = $matches[1] ?? '';
        $this->assertNotSame('', $nonce);

        preg_match_all('/<script\b([^>]*)>(.*?)<\/script>/is', $html, $scripts, PREG_SET_ORDER);
        $checked = 0;

        foreach ($scripts as [$tag, $attributes, $body]) {
            if (preg_match('/\bsrc\s*=/i', $attributes)) {
                continue;
            }

            if (preg_match('/\btype\s*=\s*["\']application\/(?:ld\+)?json/i', $attributes)) {
                continue;
            }

            if (trim($body) === '') {
                continue;
            }

            $checked++;
            $this->assertStringContainsString(
                'nonce="'.$nonce.'"',
                $attributes,
                'An executable inline script is missing the response nonce: '.substr($tag, 0, 120),
            );
        }

        if ($requireInlineScript) {
            $this->assertGreaterThan(0, $checked, 'Expected at least one executable inline bootstrap script on the page.');
        }
    }
}
