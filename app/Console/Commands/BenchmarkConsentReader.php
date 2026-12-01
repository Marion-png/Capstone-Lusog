<?php

namespace App\Console\Commands;

use App\Support\ConsentFormScanner;
use App\Support\QualityMeasures;
use App\Support\SchoolClock;
use App\Support\VlmBenchmark;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Throwable;

/**
 * The labelled test of the consent photo reader (docs/iso25010-evaluation.md
 * §5): reads a folder of photographed Sulat-Pahibalo sheets whose answers are
 * written down in advance, and scores the reader against them (VlmBenchmark).
 *
 *   php artisan quality:vlm-benchmark storage/app/vlm-benchmark
 *   php artisan quality:vlm-benchmark storage/app/vlm-benchmark --limit=10 --json=storage/app/quality/vlm.json
 *
 * The folder holds the photos and `answers.json` (the template the evaluation
 * plan gives). Every sheet must be for an **invented** learner.
 *
 * Each sheet costs the reader's daily allowance (two requests: it is read
 * twice), so a reading is kept in `readings/<photo>.json` beside the photos and
 * never repeated: run it again the next day and it carries on where it
 * stopped. `--limit` caps how many new sheets one run reads; `--score-only`
 * reads none. Nothing is written to the database.
 *
 * The reader is sent the whole sheet only. The Upload dialog also sends
 * close-ups cut in the browser, which the server cannot cut, so these figures
 * are a floor for what an adviser sees, not a ceiling.
 */
class BenchmarkConsentReader extends Command
{
    protected $signature = 'quality:vlm-benchmark
        {folder : Folder holding the photos and answers.json}
        {--limit=10 : Most sheets to read in this run (each costs two requests of the daily allowance)}
        {--score-only : Read nothing; score the readings already kept}
        {--json= : Also write the results to this file}';

    protected $description = 'Score the consent photo reader against a labelled set of sheets (FCr-1-G)';

    public function handle(ConsentFormScanner $scanner): int
    {
        $folder = rtrim((string) $this->argument('folder'), '/\\');
        $keyFile = $folder.DIRECTORY_SEPARATOR.'answers.json';

        if (! is_file($keyFile)) {
            $this->error("No answers.json in {$folder}.");

            return self::FAILURE;
        }

        $key = json_decode((string) file_get_contents($keyFile), true);

        if (! is_array($key) || ! is_array($key['forms'] ?? null) || $key['forms'] === []) {
            $this->error('answers.json has no "forms".');

            return self::FAILURE;
        }

        $readings = $folder.DIRECTORY_SEPARATOR.'readings';
        if (! is_dir($readings)) {
            mkdir($readings, 0775, true);
        }

        $schoolYear = (string) ($key['school_year'] ?? '');
        $toRead = $this->option('score-only') ? 0 : max(0, (int) $this->option('limit'));
        $read = 0;
        $stopped = null;

        foreach ($key['forms'] as $photo => $answer) {
            $kept = $readings.DIRECTORY_SEPARATOR.$photo.'.json';

            if (is_file($kept) || $read >= $toRead || $stopped !== null) {
                continue;
            }

            $path = $folder.DIRECTORY_SEPARATOR.$photo;

            if (! is_file($path)) {
                $this->warn("{$photo}: no such photo, skipped.");

                continue;
            }

            if (! $scanner->isAvailable()) {
                $stopped = 'The reader is not set up (GEMINI_API_KEY).';

                break;
            }

            $this->line("Reading {$photo} …");
            $started = microtime(true);

            try {
                $draft = $scanner->scan(new UploadedFile($path, $photo, mime_content_type($path) ?: null, null, true));
            } catch (Throwable $e) {
                // Most often the day's allowance: stop, keep what was read.
                $stopped = "{$photo}: ".$e->getMessage();

                break;
            }

            $seconds = round(microtime(true) - $started, 1);
            file_put_contents($kept, json_encode(['seconds' => $seconds, 'read_at' => SchoolClock::now()->toIso8601String(), 'draft' => $draft], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $read++;
        }

        $sheets = [];
        $wrong = [];

        foreach ($key['forms'] as $photo => $answer) {
            $kept = $readings.DIRECTORY_SEPARATOR.$photo.'.json';

            if (! is_file($kept)) {
                continue;
            }

            $saved = json_decode((string) file_get_contents($kept), true);
            $draft = (array) ($saved['draft'] ?? []);

            // The same checks the Upload dialog makes once it knows the learner
            // and the year the form is filed under.
            if (is_array($answer['learner'] ?? null)) {
                $first = (string) ($answer['learner']['first_name'] ?? '');
                $last = (string) ($answer['learner']['last_name'] ?? '');
                $draft = ConsentFormScanner::checkLearner($draft, $first, $last, trim("{$last}, {$first}", ', '));
            }

            if ($schoolYear !== '') {
                $draft = ConsentFormScanner::checkSchoolYear($draft, $schoolYear);
            }

            $sheet = VlmBenchmark::score($draft, (array) $answer) + ['seconds' => $saved['seconds'] ?? null, 'photo' => $photo];
            $sheets[] = $sheet;

            foreach ($sheet['items'] as $item) {
                if ($item['outcome'] === VlmBenchmark::WRONG) {
                    $wrong[] = [$photo, $item['kind'], $item['key'], $this->show($item['expected']), $this->show($item['read']), $item['confident_error'] ? 'NOT flagged' : 'flagged'];
                }
            }

            if ($sheet['defect'] !== null && ! $sheet['defect_caught']) {
                $wrong[] = [$photo, 'defect', $sheet['defect'], 'caught', 'missed', 'NOT flagged'];
            }
        }

        $pending = count($key['forms']) - count($sheets);
        $summary = VlmBenchmark::summarise($sheets);

        $this->newLine();
        $this->line('<options=bold>FCr-1-G  Consent photo reader against the answer key</>');
        $this->table(['Value', 'Proposed', 'Correct', 'Accuracy', 'Abstained', 'Confident errors'], array_map(
            fn (string $kind): array => [
                $kind,
                $summary['kinds'][$kind]['proposed'],
                $summary['kinds'][$kind]['correct'],
                $this->percent(QualityMeasures::percent($summary['kinds'][$kind]['correct'], $summary['kinds'][$kind]['proposed'])),
                $summary['kinds'][$kind]['abstained'],
                $summary['kinds'][$kind]['confident_errors'],
            ],
            VlmBenchmark::KINDS,
        ));
        $this->table(['Measure', 'Result'], [
            ['Sheets scored', $summary['sheets'].($pending > 0 ? " ({$pending} still to read)" : '')],
            ['Answer accuracy', $this->percent($summary['answer_accuracy'])],
            ['Field accuracy', $this->percent($summary['field_accuracy'])],
            ['Abstention rate', $this->percent($summary['abstention_rate'])],
            ['Confident-error rate', $this->percent($summary['confident_error_rate'])],
            ['Critical confident errors (answer, boxes, allergies)', $summary['critical_confident_errors']],
            ['Defective sheets caught', $summary['defects']['caught'].' / '.$summary['defects']['planted']],
            ['Turnaround (s), mean / max', $summary['turnaround_seconds'] ? $summary['turnaround_seconds']['mean'].' / '.$summary['turnaround_seconds']['max'] : '—'],
        ]);

        if ($wrong !== []) {
            $this->line('<options=bold>What the reader got wrong</>');
            $this->table(['Sheet', 'Value', 'Field', 'Key', 'Read', 'Shown to the adviser'], $wrong);
        }

        if ($read > 0) {
            $this->info("Read {$read} new sheet(s) this run.");
        }

        if ($stopped !== null) {
            $this->warn("Stopped reading: {$stopped}");
            $this->warn('Readings so far are kept; run the command again (tomorrow, if the allowance ran out) to carry on.');
        }

        if ($path = $this->option('json')) {
            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0775, true);
            }

            file_put_contents($path, json_encode(['measured_at' => SchoolClock::now()->toIso8601String(), 'pending' => $pending] + $summary + ['sheets_detail' => $sheets], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).PHP_EOL);
            $this->info("Written to {$path}");
        }

        return self::SUCCESS;
    }

    private function percent(?float $value): string
    {
        return $value === null ? '—' : number_format($value, 2).'%';
    }

    private function show(mixed $value): string
    {
        return match (true) {
            $value === null => '—',
            is_bool($value) => $value ? 'yes' : 'no',
            $value === '' => '(blank)',
            default => (string) $value,
        };
    }
}
