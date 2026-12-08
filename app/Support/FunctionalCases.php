<?php

namespace App\Support;

use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use SimpleXMLElement;

/**
 * The test cases of docs/test-cases.md and the automated tests that prove
 * each one (tests/functional-cases.php): the instrument for ISO/IEC 25023
 * FCp-1-G functional coverage and FAp-1-G functional appropriateness, read by
 * `quality:functional` and guarded by TestCaseCatalogueTest.
 *
 * A case is a working function when every test named for it passed. A test
 * that failed, errored, was skipped or did not run leaves its case counted
 * as missing (A in X = 1 − A/B), never as working.
 */
final class FunctionalCases
{
    /** Case prefix => [role, label], in the document's order. */
    public const ROLES = [
        'SN' => ['school_nurse', 'School Nurse'],
        'CS' => ['clinic_staff', 'Clinic Staff'],
        'CA' => ['class_adviser', 'Class Adviser'],
        'SH' => ['school_head', 'School Head'],
        'FC' => ['feeding_coor', 'Feeding Coordinator'],
        'CT' => ['clinic_teacher', 'Clinic Teacher'],
        'SA' => ['system_admin', 'Super Admin'],
        'AD' => ['school_admin', 'School Admin'],
        'XC' => [null, 'Cross-role and public'],
    ];

    public const DOCUMENT = 'docs/test-cases.md';

    public const MAP = 'tests/functional-cases.php';

    /** @return array<string, list<string>> case id => tests */
    public static function map(): array
    {
        return require base_path(self::MAP);
    }

    /**
     * The cases the document lists, in order.
     *
     * @return array<string, string> case id => title
     */
    public static function documented(): array
    {
        preg_match_all('/^\| ([A-Z]{2}-\d{2}) \| ([^|]+) \|/m', (string) file_get_contents(base_path(self::DOCUMENT)), $matches, PREG_SET_ORDER);

        $cases = [];
        foreach ($matches as [, $id, $title]) {
            $cases[$id] = trim($title);
        }

        return $cases;
    }

    public static function prefix(string $caseId): string
    {
        return substr($caseId, 0, 2);
    }

    /**
     * The test method a `Class::method` names, if it is one PHPUnit runs.
     */
    public static function resolve(string $test): ?ReflectionMethod
    {
        if (! preg_match('/^([A-Za-z0-9_]+)::([A-Za-z0-9_]+)$/', $test, $parts)) {
            return null;
        }

        foreach (['Tests\\Feature\\', 'Tests\\Unit\\'] as $namespace) {
            $class = $namespace.$parts[1];

            if (! class_exists($class) || ! method_exists($class, $parts[2])) {
                continue;
            }

            $method = new ReflectionMethod($class, $parts[2]);
            $isTest = str_starts_with($method->getName(), 'test')
                || $method->getAttributes(Test::class) !== []
                || str_contains((string) $method->getDocComment(), '@test');

            return $method->isPublic() && $isTest ? $method : null;
        }

        return null;
    }

    /**
     * Each test's outcome in a JUnit file: true when every run of it (every
     * data set) passed, false when any failed, errored or was skipped.
     *
     * @return array<string, bool> `Class::method` => passed
     */
    public static function outcomes(string $junitXml): array
    {
        $xml = new SimpleXMLElement($junitXml);
        $outcomes = [];

        foreach ($xml->xpath('//testcase') ?: [] as $case) {
            $class = (string) ($case['class'] ?? '');
            $name = preg_replace('/ with data set .*$/s', '', (string) ($case['name'] ?? ''));

            if ($class === '' || $name === '') {
                continue;
            }

            $key = class_basename($class).'::'.$name;
            $passed = ! isset($case->failure) && ! isset($case->error) && ! isset($case->skipped);
            $outcomes[$key] = ($outcomes[$key] ?? true) && $passed;
        }

        return $outcomes;
    }

    /**
     * FCp-1-G over every case and FAp-1-G per role, from the tests' outcomes.
     *
     * @param  array<string, bool>  $outcomes
     * @return array{roles: array<string, array{label: string, cases: int, working: int, x: float|null, missing: list<array{case: string, title: string, tests: list<string>}>}>, total: array{cases: int, working: int, x: float|null}}
     */
    public static function score(array $outcomes): array
    {
        $titles = self::documented();
        $roles = [];

        foreach (self::ROLES as $prefix => [, $label]) {
            $roles[$prefix] = ['label' => $label, 'cases' => 0, 'working' => 0, 'x' => null, 'missing' => []];
        }

        foreach (self::map() as $caseId => $tests) {
            $prefix = self::prefix($caseId);
            $roles[$prefix]['cases']++;

            $notPassing = array_values(array_filter($tests, fn (string $test): bool => ($outcomes[$test] ?? false) !== true));

            if ($tests !== [] && $notPassing === []) {
                $roles[$prefix]['working']++;
            } else {
                $roles[$prefix]['missing'][] = [
                    'case' => $caseId,
                    'title' => $titles[$caseId] ?? '',
                    'tests' => array_map(fn (string $test): string => $test.(array_key_exists($test, $outcomes) ? ' (failed)' : ' (not run)'), $notPassing ?: ['(no test)']),
                ];
            }
        }

        foreach ($roles as $prefix => $role) {
            $roles[$prefix]['x'] = $role['cases'] > 0 ? round($role['working'] / $role['cases'], 4) : null;
        }

        $cases = array_sum(array_column($roles, 'cases'));
        $working = array_sum(array_column($roles, 'working'));

        return [
            'roles' => $roles,
            'total' => ['cases' => $cases, 'working' => $working, 'x' => $cases > 0 ? round($working / $cases, 4) : null],
        ];
    }

    /**
     * The test classes the map names, for running only them.
     *
     * @return list<string>
     */
    public static function testClasses(): array
    {
        $classes = [];

        foreach (self::map() as $tests) {
            foreach ($tests as $test) {
                $classes[strtok($test, ':')] = true;
            }
        }

        $classes = array_keys($classes);
        sort($classes);

        return $classes;
    }
}
