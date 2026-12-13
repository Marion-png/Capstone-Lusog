<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The Content-Security-Policy (App\Http\Middleware\SecurityHeaders) lets a
 * page load only from this site and run only the inline scripts that carry the
 * response's nonce. These keep the pages inside it: every inline <script> has
 *
 * @nonce, no element has a handler attribute (onclick=""), nothing is loaded
 * from another site, and the files served in its place exist. The first OWASP
 * ZAP baseline scan (13 Dec 2026) raised the policy's missing default-src, its
 * script 'unsafe-inline' and the Google Fonts stylesheet without SRI.
 */
class ContentSecurityPolicyTest extends TestCase
{
    use RefreshDatabase;

    private const PUBLIC_PAGES = ['/login', '/admin-login', '/account-request', '/terms'];

    /** The markers partials/page-actions wires up in place of handler attributes. */
    private const PAGE_ACTIONS = '/\bdata-page-(?:autosubmit|confirm|print|close|copy)\b/';

    #[Test]
    public function the_policy_allows_nothing_from_another_site_and_no_inline_script_without_its_nonce(): void
    {
        $policy = $this->policy($this->get('/login'));

        $this->assertSame(["'self'"], $policy['default-src'] ?? null, 'default-src is the fallback for every directive not named.');
        $this->assertSame("'self'", $policy['script-src'][0] ?? null);
        $this->assertCount(2, $policy['script-src']);
        $this->assertMatchesRegularExpression("/^'nonce-[A-Za-z0-9]{32,}'$/", $policy['script-src'][1]);
        $this->assertSame(["'self'", "'unsafe-inline'"], $policy['style-src'] ?? null);
        $this->assertSame(["'self'", 'data:', 'blob:'], $policy['img-src'] ?? null);
        $this->assertSame(["'none'"], $policy['object-src'] ?? null);
        $this->assertSame(["'self'"], $policy['base-uri'] ?? null);
        $this->assertSame(["'self'"], $policy['frame-ancestors'] ?? null);
        $this->assertSame(["'self'"], $policy['form-action'] ?? null);

        foreach ($policy as $directive => $sources) {
            foreach ($sources as $source) {
                $this->assertDoesNotMatchRegularExpression('/\*|^https?:|\./', $source, "{$directive} allows {$source}.");
                $this->assertNotContains($source, ["'unsafe-eval'", "'unsafe-hashes'"], "{$directive} allows {$source}.");
            }
        }
    }

    #[Test]
    public function every_response_has_its_own_nonce_and_each_inline_script_carries_it(): void
    {
        $seen = [];
        $checked = 0;

        foreach (self::PUBLIC_PAGES as $url) {
            $response = $this->get($url)->assertOk();
            $nonce = $this->nonce($response);
            $seen[] = $nonce;

            preg_match_all('/<script\b([^>]*)>/i', (string) $response->getContent(), $tags);
            foreach ($tags[1] as $attributes) {
                if (str_contains($attributes, 'src=') || str_contains($attributes, 'application/json')) {
                    continue;
                }
                $this->assertStringContainsString("nonce=\"{$nonce}\"", $attributes, "An inline script on {$url} lacks the response's nonce.");
                $checked++;
            }
        }

        $this->assertGreaterThan(0, $checked, 'No inline script was checked.');
        $this->assertSame($seen, array_unique($seen), 'Two responses shared a nonce.');
    }

    #[Test]
    public function every_inline_script_in_the_views_carries_the_nonce(): void
    {
        foreach ($this->views() as $name => $source) {
            preg_match_all('/<script\b([^>]*)>/i', $source, $tags);
            foreach ($tags[1] as $attributes) {
                if (str_contains($attributes, 'src=') || str_contains($attributes, 'application/json')) {
                    continue;
                }
                $this->assertStringContainsString('@nonce', $attributes, "An inline <script> in {$name} has no @nonce, so it would not run.");
            }
        }
    }

    #[Test]
    public function no_view_uses_a_handler_attribute(): void
    {
        foreach ($this->views() as $name => $source) {
            $this->assertDoesNotMatchRegularExpression(
                '/\son[a-z]{3,}\s*=\s*["\']/i',
                $source,
                "{$name} has a handler attribute (onclick=\"\" and the like); the policy never runs one. Use partials/page-actions or a listener."
            );
        }
    }

    #[Test]
    public function a_view_that_marks_a_page_action_includes_the_script_that_runs_it(): void
    {
        foreach ($this->views() as $name => $source) {
            if ($name === 'partials/page-actions' || ! preg_match(self::PAGE_ACTIONS, $source)) {
                continue;
            }
            $this->assertStringContainsString("@include('partials.page-actions')", $source, "{$name} uses a data-page-* marker without partials/page-actions.");
        }
    }

    #[Test]
    public function no_page_loads_anything_from_another_site(): void
    {
        $external = '/<(?:script|link|img|iframe|source|audio|video|embed|object)\b[^>]*\b(?:src|href)\s*=\s*["\']?(?:https?:)?\/\//i';
        foreach ($this->views() as $name => $source) {
            $this->assertDoesNotMatchRegularExpression($external, $source, "{$name} loads a file from another site; serve it from public/.");
        }

        $stylesheets = array_merge(
            glob(resource_path('css/*.css')) ?: [],
            glob(public_path('fonts/*.css')) ?: [],
        );
        $this->assertNotEmpty($stylesheets);
        foreach ($stylesheets as $file) {
            $css = (string) file_get_contents($file);
            $this->assertDoesNotMatchRegularExpression('/(?:url\(|@import)\s*["\']?(?:https?:)?\/\//i', $css, basename($file).' loads from another site.');
        }
    }

    #[Test]
    public function the_files_served_in_place_of_the_font_host_and_the_cdn_exist(): void
    {
        $referenced = [];
        foreach ($this->views() as $source) {
            preg_match_all("/asset\('((?:fonts|js)\/[^']+)'\)/", $source, $m);
            $referenced = array_merge($referenced, $m[1]);
        }
        $this->assertContains('fonts/serif-inter.css', $referenced);
        $this->assertContains('js/chart-4.4.0.umd.js', $referenced);

        foreach (array_unique($referenced) as $path) {
            $this->assertFileExists(public_path($path));
        }

        foreach (glob(public_path('fonts/*.css')) ?: [] as $sheet) {
            preg_match_all('/url\(([^)]+)\)/', (string) file_get_contents($sheet), $m);
            $this->assertNotEmpty($m[1], basename($sheet).' names no font file.');
            foreach ($m[1] as $font) {
                $this->assertFileExists(public_path('fonts/'.trim($font, '\'" ')));
            }
        }
    }

    /** @return array<string, list<string>> directive => sources */
    private function policy($response): array
    {
        $header = (string) $response->headers->get('Content-Security-Policy');
        $this->assertNotSame('', $header, 'No Content-Security-Policy header.');

        $policy = [];
        foreach (array_filter(array_map('trim', explode(';', $header))) as $directive) {
            $parts = preg_split('/\s+/', $directive);
            $policy[strtolower(array_shift($parts))] = $parts;
        }

        return $policy;
    }

    private function nonce($response): string
    {
        $this->assertMatchesRegularExpression("/'nonce-([A-Za-z0-9]+)'/", (string) $response->headers->get('Content-Security-Policy'));
        preg_match("/'nonce-([A-Za-z0-9]+)'/", (string) $response->headers->get('Content-Security-Policy'), $m);

        return $m[1];
    }

    /** @return array<string, string> view name => source, Blade comments removed */
    private function views(): array
    {
        $views = [];
        $root = resource_path('views');
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $name = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1, -strlen('.blade.php')));
            $views[$name] = (string) preg_replace('/\{\{--.*?--\}\}/s', '', (string) file_get_contents($file->getPathname()));
        }
        $this->assertNotEmpty($views);

        return $views;
    }
}
