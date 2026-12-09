<?php

namespace App\Console\Commands;

use App\Support\QualityMeasures;
use App\Support\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * The ISO/IEC 25010 measures held in the database, computed rather than rated
 * (docs/iso25010-evaluation.md lists every measure and where the rest come
 * from). Read-only, safe against the shared database, and it names nobody.
 *
 *   php artisan quality:measure
 *   php artisan quality:measure --json=storage/app/quality/2026-12-01.json
 *   php artisan quality:measure --only=audit --since=2026-12-09
 *
 * Exit code 1 when a measure that must be perfect is not: a plaintext value in
 * an encrypted column (personal data readable by anyone with the database), an
 * altered audit entry, or a password stored any way but bcrypt / Argon2. A
 * value encrypted under another APP_KEY is reported but does not fail the run:
 * it is data already lost, not exposed, and an audit entry can never be
 * rewritten to clear it.
 */
class MeasureQuality extends Command
{
    protected $signature = 'quality:measure
        {--only=* : vlm, encryption, audit or credentials (default: all four)}
        {--since= : Also count the audit entries made from this school date on (YYYY-MM-DD)}
        {--json= : Also write the results to this file}';

    protected $description = 'Compute the ISO/IEC 25010 quality measures the database holds (read-only)';

    private const SECTIONS = ['vlm', 'encryption', 'audit', 'credentials'];

    public function handle(): int
    {
        $only = array_values(array_intersect(self::SECTIONS, $this->option('only') ?: self::SECTIONS));
        $results = ['measured_at' => SchoolClock::now()->toIso8601String()];
        $failed = false;

        if (in_array('vlm', $only, true)) {
            $results['vlm'] = $vlm = QualityMeasures::vlmCorrectness();
            $this->section('FCr-1-G  Functional correctness — consent photo reader (VLM)');
            $this->table(['Measured on', 'Proposed', 'Kept by the adviser', 'Correctness'], [
                $this->ratioRow('Parent\'s answer', $vlm['answer']),
                $this->ratioRow('Services', $vlm['services']),
                $this->ratioRow('Written fields', $vlm['fields']),
                $this->ratioRow('All values', $vlm['overall']),
            ]);
            $this->line(sprintf(
                '  %d form(s) read from a photo; %s filed with no correction; %d service row(s) left for the adviser to read.',
                $vlm['forms'],
                $this->share($vlm['forms_without_edit'], $vlm['forms']),
                $vlm['services']['abstained'],
            ));
        }

        if (in_array('encryption', $only, true)) {
            $results['encryption'] = $enc = QualityMeasures::encryption();
            $total = $enc['encrypted'] + $enc['plaintext'] + $enc['unopenable'];
            $this->section('SCo-2-G  Data encryption correctness');
            $this->table(['Table', 'Column', 'Encrypted', 'Plaintext', 'Unopenable'], array_map(
                fn (array $c): array => [$c['table'], $c['column'], $c['encrypted'], $c['plaintext'], $c['unopenable']],
                $enc['columns'],
            ));
            $this->line(sprintf(
                '  %d column(s); %d stored value(s); %s encrypted under this APP_KEY.',
                count($enc['columns']),
                $total,
                $this->share($enc['encrypted'], $total),
            ));
            if ($enc['unopenable'] > 0) {
                $this->warn(sprintf('  %d value(s) were encrypted under another APP_KEY and cannot be read: lost, not exposed.', $enc['unopenable']));
            }

            $failed = $failed || $enc['plaintext'] > 0;
        }

        if (in_array('audit', $only, true)) {
            $since = filled($this->option('since'))
                ? CarbonImmutable::parse((string) $this->option('since'), (string) config('app.school_timezone'))->startOfDay()
                : null;
            $results['audit'] = $audit = QualityMeasures::auditTrail($since);
            $sealed = $audit['sealed'] + $audit['altered'];
            $this->section('SIn-1-G / SAc-1-G / SAc-2-S  Audit trail');
            $this->table(['Measure', 'Count', 'Ratio'], [
                ['Entries', $audit['entries'], ''],
                ['Sealed and unaltered', $audit['sealed'], $this->share($audit['sealed'], $sealed)],
                ['Altered', $audit['altered'], ''],
                ['Written before sealing', $audit['unsealed'], ''],
                ['Name who acted', $audit['attributed'], $this->share($audit['attributed'], $audit['entries'])],
                ...($since === null ? [] : [
                    ['Entries from '.$since->toDateString(), $audit['since_entries'], ''],
                    ['  of which name who acted', $audit['since_attributed'], $this->share($audit['since_attributed'], $audit['since_entries'])],
                ]),
                ['Ids missing between first and last', $audit['missing_ids'], ''],
            ]);
            $this->line(sprintf('  Kept from %s to %s.', $audit['first_entry'] ?? '—', $audit['last_entry'] ?? '—'));
            $this->line(sprintf('  Newest entry naming nobody: %s.', $audit['last_unattributed'] ?? 'none'));
            $failed = $failed || $audit['altered'] > 0;
        }

        if (in_array('credentials', $only, true)) {
            $results['credentials'] = $cred = QualityMeasures::credentials();
            $this->section('SAu-2-S  Authentication rules conformity — password storage');
            $this->table(['Accounts', 'bcrypt / Argon2', 'Other algorithm', 'No password'], [[
                $cred['accounts'],
                $cred['strong'].' ('.$this->share($cred['strong'], $cred['accounts']).')',
                $cred['other'],
                $cred['empty'],
            ]]);
            $failed = $failed || $cred['other'] > 0;
        }

        if ($path = $this->option('json')) {
            $dir = dirname($path);

            if (! is_dir($dir)) {
                mkdir($dir, 0775, true);
            }

            file_put_contents($path, json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL);
            $this->info("Written to {$path}");
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function section(string $title): void
    {
        $this->newLine();
        $this->line("<options=bold>{$title}</>");
    }

    /** @param array{proposed: int, correct: int} $ratio */
    private function ratioRow(string $label, array $ratio): array
    {
        return [$label, $ratio['proposed'], $ratio['correct'], $this->share($ratio['correct'], $ratio['proposed'])];
    }

    private function share(int $count, int $total): string
    {
        $percent = QualityMeasures::percent($count, $total);

        return $percent === null ? '—' : number_format($percent, 2).'%';
    }
}
