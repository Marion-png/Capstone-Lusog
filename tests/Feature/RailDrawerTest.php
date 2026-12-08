<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Below 900px wide every role's rail used to vanish and leave a tablet or
 * phone with no way between tabs (ISO/IEC 25023 PAd-1-G). partials/rail-drawer
 * turns the rail into a drawer behind a menu button. These tests keep every
 * rail on it, once per page, and keep the drawer from naming any rail's own
 * classes, since it is emitted on every page.
 */
class RailDrawerTest extends TestCase
{
    use RefreshDatabase;

    /** One page per rail, the clinic's shared pages and the retired Deworming rail included. */
    public static function railPages(): array
    {
        return [
            'school nurse' => ['/dashboard/school-nurse', 'school_nurse'],
            'school nurse deworming' => ['/dashboard/school-nurse/deworming', 'school_nurse'],
            'clinic staff' => ['/dashboard/clinic-staff', 'clinic_staff'],
            'clinic staff on a shared clinic page' => ['/dashboard/consultation-log', 'clinic_staff'],
            'clinic teacher' => ['/dashboard/clinic-teacher', 'clinic_teacher'],
            'class adviser' => ['/dashboard/class-adviser', 'class_adviser'],
            'school head' => ['/dashboard/school-head', 'school_head'],
            'feeding coordinator' => ['/dashboard/feedingcor-dashboard', 'feeding_coor'],
            'super admin' => ['/dashboard/system-admin', 'system_admin'],
        ];
    }

    private function sessionFor(string $role): array
    {
        return [
            'active_role' => $role,
            'active_name' => 'Test User',
            'active_username' => 'tester',
            'active_school_name' => 'Sta. Ana National High School',
            'active_institution_id' => 1,
            'assigned_grade_level' => 'Grade 7',
            'assigned_section' => 'Rizal',
        ];
    }

    /**
     * @dataProvider railPages
     */
    public function test_every_rail_opens_as_a_drawer_on_a_narrow_screen(string $uri, string $role): void
    {
        $html = $this->withSession($this->sessionFor($role))->get($uri)->assertOk()->getContent();

        $this->assertSame(
            1,
            preg_match_all('#<aside [^>]*\bdata-rail\b#', $html),
            "{$uri} must mark exactly one rail for the drawer."
        );
        $this->assertSame(
            1,
            substr_count($html, "document.querySelector('aside[data-rail]')"),
            "{$uri} must carry the drawer's script exactly once."
        );
        $this->assertStringContainsString('@media screen and (max-width: 900px)', $html);
        $this->assertStringContainsString('html aside[data-rail]', $html, "{$uri} must keep its rail reachable below 900px.");
    }

    public function test_every_rail_partial_includes_the_drawer(): void
    {
        $rails = 0;
        foreach (glob(resource_path('views/partials/*.blade.php')) as $file) {
            $blade = file_get_contents($file);
            if (! preg_match('#<aside class="(asb-sidebar|sidebar|nsb)"#', $blade)) {
                continue;
            }
            $rails++;
            $name = basename($file);
            $this->assertMatchesRegularExpression(
                "#@include\('partials\.rail-drawer'\)\s*<aside class=\"(asb-sidebar|sidebar|nsb)\" data-rail>#",
                $blade,
                "{$name} must include partials.rail-drawer just before its <aside data-rail>."
            );
        }

        $this->assertSame(8, $rails, 'Expected the eight rail partials.');
    }

    public function test_the_drawer_names_no_rail_class_and_stays_off_paper(): void
    {
        $drawer = file_get_contents(resource_path('views/partials/rail-drawer.blade.php'));

        foreach (['nsb', 'ann-board', 'asb-sidebar', '.sidebar'] as $class) {
            $this->assertStringNotContainsString($class, $drawer, "The drawer must not name {$class}.");
        }
        $this->assertStringNotContainsString('@media print', $drawer);
        $this->assertStringNotContainsString('setTimeout', $drawer, 'Nothing may wait between a click and its navigation.');
    }
}
