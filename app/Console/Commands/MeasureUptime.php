<?php

namespace App\Console\Commands;

use App\Support\QualityMeasures;
use App\Support\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * Availability of the deployed site, from the checks the Uptime workflow
 * (.github/workflows/uptime.yml) makes every 5 minutes: RAv-1-G system
 * availability and RAv-2-G mean down time in docs/iso25010-evaluation.md.
 *
 *   php artisan quality:uptime
 *   php artisan quality:uptime --since=2026-12-02 --until=2026-12-31 --json=storage/app/quality/uptime.json
 *
 * A check passed is a run that succeeded; a check failed is a run that failed
 * or timed out. Runs GitHub skipped or cancelled are not checks either way.
 * Failed checks less than two intervals apart are one outage, lasting one
 * interval per failed check — an estimate good to the interval, which is the
 * resolution a 5-minute check has.
 *
 * It reads GitHub's public API, which answers 60 requests an hour without a
 * token; a month of checks takes a handful.
 */
class MeasureUptime extends Command
{
    protected $signature = 'quality:uptime
        {--repo=Marion-png/Capstone-Lusog : The GitHub repository the workflow runs in}
        {--workflow=uptime.yml : The workflow file}
        {--since= : First day counted (YYYY-MM-DD; default: 30 days ago)}
        {--until= : Last day counted (YYYY-MM-DD; default: today)}
        {--interval=5 : Minutes between checks}
        {--json= : Also write the results to this file}';

    protected $description = 'Availability and mean down time of the deployed site, from the Uptime workflow (RAv-1-G, RAv-2-G)';

    public function handle(): int
    {
        $until = $this->option('until') ?: SchoolClock::today();
        $since = $this->option('since') ?: CarbonImmutable::parse($until)->subDays(30)->toDateString();
        $interval = max(1, (int) $this->option('interval'));
        $base = 'https://api.github.com/repos/'.$this->option('repo').'/actions/workflows/'.$this->option('workflow').'/runs';
        $window = "{$since}..{$until}";

        $count = function (string $status) use ($base, $window): ?int {
            $response = $this->github()->get($base, ['status' => $status, 'created' => $window, 'per_page' => 1]);

            return $response->successful() ? (int) $response->json('total_count') : null;
        };

        $passed = $count('success');
        $failed = $count('failure');
        $timedOut = $count('timed_out');

        if ($passed === null || $failed === null || $timedOut === null) {
            $this->error('GitHub did not answer. Is the workflow pushed to the repository, and the repository name right?');

            return self::FAILURE;
        }

        $failures = [];
        foreach (['failure', 'timed_out'] as $status) {
            for ($page = 1; $page <= 20; $page++) {
                $runs = $this->github()->get($base, ['status' => $status, 'created' => $window, 'per_page' => 100, 'page' => $page])->json('workflow_runs') ?? [];

                foreach ($runs as $run) {
                    $failures[] = CarbonImmutable::parse($run['run_started_at'] ?? $run['created_at']);
                }

                if (count($runs) < 100) {
                    break;
                }
            }
        }

        // Failed checks within two intervals of each other are one outage.
        usort($failures, fn ($a, $b) => $a <=> $b);
        $outages = [];
        foreach ($failures as $at) {
            $last = array_key_last($outages);

            if ($last !== null && $outages[$last]['last']->diffInMinutes($at) <= 2 * $interval) {
                $outages[$last]['last'] = $at;
                $outages[$last]['checks']++;
            } else {
                $outages[] = ['first' => $at, 'last' => $at, 'checks' => 1];
            }
        }

        $checks = $passed + $failed + $timedOut;
        $downMinutes = ($failed + $timedOut) * $interval;
        $result = [
            'measured_at' => SchoolClock::now()->toIso8601String(),
            'window' => ['since' => $since, 'until' => $until],
            'checks' => $checks,
            'passed' => $passed,
            'failed' => $failed + $timedOut,
            'availability' => QualityMeasures::percent($passed, $checks),
            'outages' => count($outages),
            'down_minutes' => $downMinutes,
            'mean_down_minutes' => $outages === [] ? 0 : round($downMinutes / count($outages), 1),
            'outage_list' => array_map(fn ($o) => [
                'from' => SchoolClock::local($o['first'])?->toDateTimeString(),
                'to' => SchoolClock::local($o['last'])?->toDateTimeString(),
                'checks_failed' => $o['checks'],
            ], $outages),
        ];

        $this->table(['Window', 'Checks', 'Passed', 'Failed', 'Availability (RAv-1-G)', 'Outages', 'Mean down time (RAv-2-G)'], [[
            "{$since} to {$until}",
            $checks,
            $passed,
            $result['failed'],
            $result['availability'] === null ? '—' : number_format($result['availability'], 2).'%',
            $result['outages'],
            $result['mean_down_minutes'].' min',
        ]]);

        if ($result['outage_list'] !== []) {
            $this->table(['Outage from (PHT)', 'to', 'Checks failed'], array_map('array_values', $result['outage_list']));
        }

        if ($checks === 0) {
            $this->warn('No checks in this window yet: the workflow starts once .github/workflows/uptime.yml is on the main branch.');
        }

        if ($path = $this->option('json')) {
            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0775, true);
            }

            file_put_contents($path, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL);
            $this->info("Written to {$path}");
        }

        return self::SUCCESS;
    }

    private function github()
    {
        return Http::acceptJson()
            ->withHeaders(['X-GitHub-Api-Version' => '2022-11-28', 'User-Agent' => 'lusog-quality-uptime'])
            ->timeout(30);
    }
}
