<?php

namespace Tests\Feature;

use App\Models\Institution;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * ISO/IEC 25023 CCo-1-G, co-existence: the system shares a computer, a
 * browser and a school's connection with other products — LIS and DepEd
 * mail in the next tab, Excel or Google Sheets opening its exports, a PDF
 * reader, other people on the same connection. It must neither disturb them
 * nor be disturbed by them. The exports' file types are asserted where each
 * export is tested (SbfpFormDownloadTest, MlatExportTest,
 * SchoolHeadReportExportTest); this covers the browser and the connection.
 */
class CoexistenceTest extends TestCase
{
    use RefreshDatabase;

    /** Another site in the next tab can neither read the session nor be read by it. */
    #[Test]
    public function the_session_cookie_belongs_to_this_site_alone(): void
    {
        $response = $this->get('/login')->assertOk();

        $cookie = collect($response->headers->getCookies())
            ->first(fn ($cookie) => $cookie->getName() === config('session.cookie'));

        $this->assertNotNull($cookie, 'The sign-in page sets no session cookie.');
        $this->assertNull($cookie->getDomain(), 'The session cookie is sent to other hosts.');
        $this->assertSame('/', $cookie->getPath());
        $this->assertTrue($cookie->isHttpOnly(), 'A script on the page could read the session cookie.');
        $this->assertSame('lax', strtolower((string) $cookie->getSameSite()));
    }

    /** No page frames another site, is framed by one, or posts a form to one. */
    #[Test]
    public function the_pages_keep_to_their_own_site(): void
    {
        $response = $this->get('/login')->assertOk();

        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $csp = (string) $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("frame-ancestors 'self'", $csp);
        $this->assertStringContainsString("form-action 'self'", $csp);

        // Nothing loosens the browser's walls between this site and the next.
        $loosening = [];
        foreach ((new Finder)->files()->in(resource_path('views'))->name('*.blade.php') as $view) {
            $source = $view->getContents();

            if (preg_match('/document\.domain\s*=|document\.cookie\s*=[^;\n]*domain=/i', $source)) {
                $loosening[] = $view->getRelativePathname();
            }
        }

        $this->assertSame([], $loosening, 'A page relaxes the same-origin rule: '.implode(', ', $loosening));
    }

    /**
     * Pages left open poll for changes. On a school connection shared with
     * everyone else, each open page asks a small question at a slow pace and
     * reads the page again only when something moved.
     */
    #[Test]
    public function the_live_refresh_costs_a_shared_connection_little(): void
    {
        $school = Institution::create(['name' => 'Coexistence School', 'status' => 'active']);

        $session = [
            'active_role' => 'school_nurse',
            'active_name' => 'Nurse Bagwis',
            'active_username' => 'nurse.bagwis',
            'active_school_name' => $school->name,
            'active_institution_id' => $school->id,
        ];

        $response = $this->withSession($session)->getJson(route('workspace.pulse'))->assertOk();

        $this->assertLessThan(200, strlen((string) $response->getContent()), 'The pulse answer is no longer a small stamp.');

        $partial = (string) file_get_contents(resource_path('views/partials/workspace-live.blade.php'));
        $this->assertMatchesRegularExpression('/const PULSE_MS = (\d+);/', $partial);
        preg_match('/const PULSE_MS = (\d+);/', $partial, $interval);
        $this->assertGreaterThanOrEqual(15000, (int) $interval[1], 'An open page polls more often than every 15 seconds.');
    }
}
