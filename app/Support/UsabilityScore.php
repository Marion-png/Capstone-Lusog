<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Scores a task-based usability test recorded as docs/usability-test.md
 * describes: task completion rate, user-based FAp-1-G per role, time on
 * task, errors, first-click success and the learning curve.
 */
final class UsabilityScore
{
    public const COLUMNS = ['participant', 'role', 'case', 'attempt', 'outcome', 'seconds', 'errors', 'first_click'];

    public const OUTCOMES = ['completed', 'assisted', 'failed'];

    /**
     * @return array{attempts: int, participants: int, completion_rate: float|null, first_click_success: float|null, errors_per_attempt: float|null, learning_curve: float|null, roles: array<string, array{tasks: int, unaided: int, fap: float|null, completion_rate: float|null}>, cases: array<string, array{attempts: int, mean_seconds: float|null}>}
     */
    public static function fromCsv(string $csv): array
    {
        $lines = array_values(array_filter(preg_split('/\r\n|\r|\n/', trim($csv)) ?: [], fn (string $line): bool => trim($line) !== ''));
        $header = array_map(fn ($cell): string => strtolower(trim((string) $cell)), str_getcsv(array_shift($lines) ?? '', ',', '"', ''));

        if (array_diff(self::COLUMNS, $header) !== []) {
            throw new InvalidArgumentException('The sheet needs the columns: '.implode(', ', self::COLUMNS).'.');
        }

        $rows = [];
        foreach ($lines as $number => $line) {
            $row = array_combine($header, array_pad(array_map('trim', str_getcsv($line, ',', '"', '')), count($header), ''));
            $row['outcome'] = strtolower($row['outcome']);

            if (! in_array($row['outcome'], self::OUTCOMES, true) || ! in_array($row['attempt'], ['1', '2'], true) || ! is_numeric($row['seconds'])) {
                throw new InvalidArgumentException('Line '.($number + 2).' is not a valid attempt (outcome, attempt 1 or 2, seconds).');
            }

            $rows[] = $row;
        }

        $first = array_values(array_filter($rows, fn (array $row): bool => $row['attempt'] === '1'));
        $ratio = fn (int $a, int $b): ?float => $b > 0 ? round($a / $b, 4) : null;

        // Per role: a task (participant + case) counts as met only when its
        // first attempt was completed unaided.
        $roles = [];
        foreach ($first as $row) {
            $role = $row['role'];
            $roles[$role] ??= ['tasks' => 0, 'unaided' => 0, 'fap' => null, 'completion_rate' => null];
            $roles[$role]['tasks']++;
            $roles[$role]['unaided'] += $row['outcome'] === 'completed' ? 1 : 0;
        }
        foreach ($roles as $role => $counts) {
            $roles[$role]['fap'] = $ratio($counts['unaided'], $counts['tasks']);
            $roles[$role]['completion_rate'] = $roles[$role]['fap'];
        }
        ksort($roles);

        $cases = [];
        foreach ($first as $row) {
            $cases[$row['case']][] = (float) $row['seconds'];
        }
        ksort($cases);
        $cases = array_map(fn (array $seconds): array => ['attempts' => count($seconds), 'mean_seconds' => round(array_sum($seconds) / count($seconds), 1)], $cases);

        // Learning curve: attempt 2 ÷ attempt 1 for the same participant and case.
        $byTask = [];
        foreach ($rows as $row) {
            $byTask[$row['participant'].'|'.$row['case']][$row['attempt']] = (float) $row['seconds'];
        }
        $pairs = array_filter($byTask, fn (array $attempts): bool => isset($attempts['1'], $attempts['2']) && $attempts['1'] > 0);
        $curve = $pairs === [] ? null : round(array_sum(array_map(fn (array $a): float => $a['2'] / $a['1'], $pairs)) / count($pairs), 4);

        return [
            'attempts' => count($rows),
            'participants' => count(array_unique(array_column($rows, 'participant'))),
            'completion_rate' => $ratio(count(array_filter($rows, fn (array $row): bool => $row['outcome'] === 'completed')), count($rows)),
            'first_click_success' => $ratio(count(array_filter($first, fn (array $row): bool => strtolower($row['first_click']) === 'yes')), count($first)),
            'errors_per_attempt' => $rows === [] ? null : round(array_sum(array_map(fn (array $row): int => (int) $row['errors'], $rows)) / count($rows), 2),
            'learning_curve' => $curve,
            'roles' => $roles,
            'cases' => $cases,
        ];
    }
}
