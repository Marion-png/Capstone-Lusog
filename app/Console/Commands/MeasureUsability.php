<?php

namespace App\Console\Commands;

use App\Support\UsabilityScore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;

/**
 * Scores the task-based usability test (docs/usability-test.md) from its
 * results sheet: completion rate, FAp-1-G per role from users, time on task,
 * errors, first-click success and the learning curve.
 *
 *   php artisan quality:usability storage/app/quality/usability.csv --json=storage/app/quality/usability.json
 */
class MeasureUsability extends Command
{
    protected $signature = 'quality:usability
        {sheet : The results sheet (CSV, columns as docs/usability/results.example.csv)}
        {--json= : Also write the results to this file}';

    protected $description = 'Task completion, time on task, first-click success and learning curve from a usability test sheet';

    public function handle(): int
    {
        $sheet = (string) $this->argument('sheet');

        if (! is_file($sheet)) {
            $this->error("No results sheet at {$sheet}.");

            return self::FAILURE;
        }

        try {
            $score = UsabilityScore::fromCsv((string) file_get_contents($sheet));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $ratio = fn (?float $x): string => $x === null ? '—' : number_format($x, 2);

        $this->line("{$score['attempts']} attempts by {$score['participants']} participant(s)");
        $this->table(['Measure', 'Value', 'Target'], [
            ['Task completion rate', $ratio($score['completion_rate']), '≥ 0.90'],
            ['First-click success', $ratio($score['first_click_success']), '≥ 0.80'],
            ['Learning curve (attempt 2 ÷ 1)', $ratio($score['learning_curve']), '≤ 0.70'],
            ['Errors per attempt', $score['errors_per_attempt'] ?? '—', '—'],
        ]);
        $this->table(['Role', 'Tasks', 'Completed unaided', 'FAp-1-G (users)'], array_map(
            fn (string $role, array $r): array => [$role, $r['tasks'], $r['unaided'], $ratio($r['fap'])],
            array_keys($score['roles']), $score['roles']
        ));
        $this->table(['Case', 'Attempts', 'Mean seconds'], array_map(
            fn (string $case, array $c): array => [$case, $c['attempts'], $c['mean_seconds']],
            array_keys($score['cases']), $score['cases']
        ));

        if ($path = $this->option('json')) {
            File::ensureDirectoryExists(dirname($path));
            File::put($path, json_encode(['measured_at' => now()->toIso8601String(), 'sheet' => $sheet] + $score, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL);
            $this->info("Written to {$path}");
        }

        return self::SUCCESS;
    }
}
