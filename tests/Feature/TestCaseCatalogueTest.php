<?php

namespace Tests\Feature;

use App\Support\AccountSettings;
use App\Support\FunctionalCases;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The functional-suitability instrument stays whole (ISO/IEC 25023 FCp-1-G,
 * FAp-1-G): every case in docs/test-cases.md names the automated tests that
 * prove it, every test named exists, and every role has its cases.
 */
class TestCaseCatalogueTest extends TestCase
{
    #[Test]
    public function every_documented_case_is_mapped_and_nothing_else_is(): void
    {
        $documented = array_keys(FunctionalCases::documented());
        $mapped = array_keys(FunctionalCases::map());

        $this->assertNotEmpty($documented);
        $this->assertSame([], array_values(array_diff($documented, $mapped)), 'Cases in the document with no tests named for them.');
        $this->assertSame([], array_values(array_diff($mapped, $documented)), 'Cases mapped that the document does not list.');
        $this->assertSame(count($documented), count(array_unique($documented)), 'A case id appears twice in the document.');
    }

    #[Test]
    public function every_case_names_at_least_one_test_and_each_one_exists(): void
    {
        $unknown = [];

        foreach (FunctionalCases::map() as $caseId => $tests) {
            $this->assertNotEmpty($tests, "{$caseId} names no test.");

            foreach ($tests as $test) {
                if (FunctionalCases::resolve($test) === null) {
                    $unknown[] = "{$caseId}: {$test}";
                }
            }
        }

        $this->assertSame([], $unknown, "Tests named in tests/functional-cases.php that PHPUnit does not run:\n".implode("\n", $unknown));
    }

    #[Test]
    public function every_role_has_its_own_cases(): void
    {
        $prefixesByRole = [];
        foreach (FunctionalCases::ROLES as $prefix => [$role]) {
            if ($role !== null) {
                $prefixesByRole[$role] = $prefix;
            }
        }

        $counts = array_count_values(array_map(FunctionalCases::prefix(...), array_keys(FunctionalCases::map())));

        foreach ([...AccountSettings::SCHOOL_ROLES, 'system_admin', 'school_admin'] as $role) {
            $this->assertArrayHasKey($role, $prefixesByRole, "{$role} has no section in docs/test-cases.md.");
            $this->assertGreaterThan(0, $counts[$prefixesByRole[$role]] ?? 0, "{$role} has no test cases.");
        }

        foreach (array_keys($counts) as $prefix) {
            $this->assertArrayHasKey($prefix, FunctionalCases::ROLES, "Case prefix {$prefix} belongs to no role.");
        }

        foreach (AccountSettings::RETIRED_ROLES as $retired) {
            $this->assertArrayNotHasKey($retired, $prefixesByRole, "{$retired} is retired and keeps no cases.");
        }
    }

    #[Test]
    public function a_case_is_working_only_when_every_test_named_for_it_passed(): void
    {
        $map = FunctionalCases::map();
        $tests = $map['SN-18'];

        $all = [];
        foreach ($map as $named) {
            foreach ($named as $test) {
                $all[$test] = true;
            }
        }

        $score = FunctionalCases::score($all);
        $this->assertSame(1.0, (float) $score['total']['x']);
        $this->assertSame([], $score['roles']['SN']['missing']);

        $oneFailed = array_merge($all, [$tests[0] => false]);
        $score = FunctionalCases::score($oneFailed);
        $this->assertSame($score['roles']['SN']['cases'] - 1, $score['roles']['SN']['working']);
        $this->assertSame('SN-18', $score['roles']['SN']['missing'][0]['case']);
        $this->assertStringEndsWith('(failed)', $score['roles']['SN']['missing'][0]['tests'][0]);

        $notRun = $all;
        unset($notRun[$tests[0]]);
        $this->assertStringEndsWith('(not run)', FunctionalCases::score($notRun)['roles']['SN']['missing'][0]['tests'][0]);
    }

    #[Test]
    public function a_junit_file_is_read_per_test_across_its_data_sets(): void
    {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<testsuites>
  <testsuite name="Feature">
    <testcase name="it_passes" class="Tests\Feature\ExampleCaseTest" classname="Tests.Feature.ExampleCaseTest"/>
    <testcase name="it_fails" class="Tests\Feature\ExampleCaseTest" classname="Tests.Feature.ExampleCaseTest"><failure type="x">no</failure></testcase>
    <testcase name="it_is_skipped" class="Tests\Feature\ExampleCaseTest" classname="Tests.Feature.ExampleCaseTest"><skipped/></testcase>
    <testsuite name="Tests\Feature\ExampleCaseTest::per_role">
      <testcase name="per_role with data set &quot;nurse&quot;" class="Tests\Feature\ExampleCaseTest" classname="Tests.Feature.ExampleCaseTest"/>
      <testcase name="per_role with data set &quot;head&quot;" class="Tests\Feature\ExampleCaseTest" classname="Tests.Feature.ExampleCaseTest"><error type="x">no</error></testcase>
    </testsuite>
  </testsuite>
</testsuites>
XML;

        $this->assertSame([
            'ExampleCaseTest::it_passes' => true,
            'ExampleCaseTest::it_fails' => false,
            'ExampleCaseTest::it_is_skipped' => false,
            'ExampleCaseTest::per_role' => false,
        ], FunctionalCases::outcomes($xml));
    }
}
