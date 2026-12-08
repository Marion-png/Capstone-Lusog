<?php

namespace App\Console\Commands;

use App\Support\FunctionalCases;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

/**
 * Functional completeness and appropriateness from the test cases:
 * FCp-1-G functional coverage over every case in docs/test-cases.md, and
 * FAp-1-G per role over that role's cases (docs/iso25010-evaluation.md §2.1).
 *
 *   php artisan quality:functional
 *   php artisan quality:functional storage/app/quality/junit.xml --json=storage/app/quality/functional.json
 *
 * Without a JUnit file it runs the tests tests/functional-cases.php names
 * (on the in-memory test database, never Railway) and reads their results.
 * With one — `php artisan test --log-junit=<file>` — it reads that run.
 * A case counts as working only when every test named for it passed.
 */
class MeasureFunctionalSuitability extends Command
{
    protected $signature = 'quality:functional
        {junit? : A JUnit file from a test run already made}
        {--json= : Also write the results to this file}';

    protected $description = 'Functional completeness (FCp-1-G) and appropriateness per role (FAp-1-G), from the test cases and their tests';

    public function handle(): int
    {
        $junit = $this->argument('junit');

        if ($junit === null) {
            $junit = $this->runMappedTests();

            if ($junit === null) {
                return self::FAILURE;
            }
        } elseif (! is_file($junit)) {
            $this->error("No JUnit file at {$junit}.");

            return self::FAILURE;
        }

        $score = FunctionalCases::score(FunctionalCases::outcomes((string) file_get_contents($junit)));

        $this->line('Functional suitability, ISO/IEC 25023 — cases in '.FunctionalCases::DOCUMENT);
        $this->newLine();

        $rows = [];
        foreach ($score['roles'] as $role) {
            $rows[] = [$role['label'], $role['cases'], $role['working'], $role['cases'] - $role['working'], $this->ratio($role['x'])];
        }
        $rows[] = ['All cases (FCp-1-G)', $score['total']['cases'], $score['total']['working'], $score['total']['cases'] - $score['total']['working'], $this->ratio($score['total']['x'])];

        $this->table(['Role (FAp-1-G)', 'Cases (B)', 'Working', 'Missing or failing (A)', 'X = 1 − A/B'], $rows);

        foreach ($score['roles'] as $role) {
            foreach ($role['missing'] as $missing) {
                $this->warn("{$missing['case']} {$missing['title']}: ".implode('; ', $missing['tests']));
            }
        }

        if ($path = $this->option('json')) {
            File::ensureDirectoryExists(dirname($path));
            File::put($path, json_encode(['measured_at' => now()->toIso8601String(), 'junit' => $junit] + $score, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).PHP_EOL);
            $this->info("Written to {$path}");
        }

        return $score['total']['working'] === $score['total']['cases'] ? self::SUCCESS : self::FAILURE;
    }

    /** Runs only the mapped tests and returns the JUnit file they wrote. */
    private function runMappedTests(): ?string
    {
        // A cached configuration would point the tests at the deployed
        // database; phpunit.xml's in-memory SQLite applies only without one.
        $this->callSilently('config:clear');

        $junit = storage_path('app/quality/junit-functional.xml');
        File::ensureDirectoryExists(dirname($junit));
        File::delete($junit);

        $classes = array_map(fn (string $class): string => preg_quote($class, '/'), FunctionalCases::testClasses());
        $filter = '/\\\\(?:'.implode('|', $classes).')::/';

        $this->line('Running the tests of '.count($classes).' test classes the cases name…');

        // Opcache off: on a machine short of memory its file mapping fails
        // part-way through a long run and the run hangs.
        //
        // The environment is given, never inherited as it stands: this
        // command has loaded .env, and a child that inherits its DB_URL runs
        // RefreshDatabase against Railway, which drops every table (it did,
        // on 8 December 2026). phpunit.xml forces the same values and
        // Tests\TestCase refuses any other database; this is the third lock.
        $process = new Process([
            PHP_BINARY, '-d', 'memory_limit=1G', '-d', 'opcache.enable=0', '-d', 'opcache.enable_cli=0',
            base_path('vendor/phpunit/phpunit/phpunit'),
            '--log-junit', $junit,
            '--filter', $filter,
        ], base_path(), [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => ':memory:',
            'DB_URL' => '',
            'DATABASE_URL' => '',
        ], null, null);

        $process->run(function (string $type, string $output): void {
            if ($this->getOutput()->isVerbose()) {
                $this->getOutput()->write($output);
            }
        });

        if (! is_file($junit)) {
            $this->error('PHPUnit wrote no results.');
            $this->line(trim($process->getOutput()."\n".$process->getErrorOutput()));

            return null;
        }

        return $junit;
    }

    private function ratio(?float $x): string
    {
        return $x === null ? '—' : number_format($x, 2);
    }
}
