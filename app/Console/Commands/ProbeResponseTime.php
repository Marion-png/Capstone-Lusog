<?php

namespace App\Console\Commands;

use App\Support\SchoolClock;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Times real requests against a running LUSOG, for the performance efficiency
 * measures in docs/iso25010-evaluation.md (PTb-1-G mean response time,
 * PTb-2-G response time adequacy, PTb-5-G mean throughput, PCa-2-G user access
 * capacity).
 *
 * The deployed service sees too little traffic for its own latency figures to
 * mean anything, so the time is measured on purpose: each path is requested
 * `--runs` times, `--concurrency` at once, after one warm-up request that is
 * not counted. The time is the client's, from the first byte sent to the last
 * byte received, which is what a user waits for. Run it from the network the
 * school uses, and say where it was run from when reporting it.
 *
 *   php artisan quality:probe https://sigla-web.up.railway.app
 *   php artisan quality:probe https://sigla-web.up.railway.app --username=tester.nurse --school=60 \
 *       --path=dashboard/school-nurse --path=dashboard/student-health-records --runs=30 --concurrency=5
 *
 * With --username it signs in first, as a person would (the password is asked
 * for, or read from a file with --password-file; never pass it on the command
 * line. Standard input is not offered: an Artisan command finds it already
 * read). Signing in and every page it opens are written to the audit
 * trail like any visit, so use a tester account. A page that answers anything
 * but 200 — a redirect to the sign-in page included — counts as a failure.
 */
class ProbeResponseTime extends Command
{
    protected $signature = 'quality:probe
        {url? : The site to measure (default: APP_URL)}
        {--path=* : A path to request, repeatable (default: /login)}
        {--runs=20 : Rounds per path}
        {--concurrency=1 : Requests sent at once in each round}
        {--username= : Sign in as this account before measuring}
        {--school= : The account\'s institution id, when the username exists in more than one school}
        {--password-file= : Read the password from this file (its first line)}
        {--timeout=30 : Seconds before one request is given up}
        {--json= : Also write the results to this file}';

    protected $description = 'Measure response time and throughput of a running LUSOG (PTb-1-G, PTb-5-G, PCa-2-G)';

    /**
     * Asked for as a browser asks. Guzzle sends no Accept-Encoding of its own,
     * so without this the site answers uncompressed: Health Records went out as
     * 2.5 MB instead of 0.2 MB and the probe timed a download no browser makes.
     */
    private const BROWSER_HEADERS = [
        'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'Accept-Encoding' => 'gzip, deflate',
    ];

    public function handle(): int
    {
        $base = rtrim((string) ($this->argument('url') ?: config('app.url')), '/');
        $paths = $this->option('path') ?: ['/login'];
        $runs = max(1, (int) $this->option('runs'));
        $concurrency = max(1, (int) $this->option('concurrency'));
        $timeout = max(1, (int) $this->option('timeout'));
        $jar = new CookieJar;

        if ($username = $this->option('username')) {
            if (! $this->signIn($base, $username, $jar, $timeout)) {
                return self::FAILURE;
            }
        }

        $results = [
            'measured_at' => SchoolClock::now()->toIso8601String(),
            'base_url' => $base,
            'signed_in' => (bool) $username,
            'runs' => $runs,
            'concurrency' => $concurrency,
            'paths' => [],
        ];

        foreach ($paths as $path) {
            $path = '/'.ltrim($path, '/');
            $url = $base.$path;

            // Warm-up: the first request after a quiet spell starts the PHP
            // worker and fills its caches, which no user after it waits for.
            $this->client($jar, $timeout)->get($url);

            $times = [];
            $succeeded = 0;
            $failures = [];
            $started = microtime(true);

            for ($round = 0; $round < $runs; $round++) {
                $responses = Http::pool(function (Pool $pool) use ($concurrency, $url, $jar, $timeout): array {
                    $requests = [];

                    for ($i = 0; $i < $concurrency; $i++) {
                        $requests[] = $pool->withOptions(['cookies' => $jar])->withHeaders(self::BROWSER_HEADERS)->withoutRedirecting()->timeout($timeout)->get($url);
                    }

                    return $requests;
                });

                foreach ($responses as $response) {
                    if (! $response instanceof Response) {
                        $failures[] = 'no response';

                        continue;
                    }

                    if ($response->status() !== 200) {
                        $failures[] = (string) $response->status();

                        continue;
                    }

                    $succeeded++;
                    $seconds = $response->transferStats?->getTransferTime();

                    if ($seconds !== null) {
                        $times[] = $seconds * 1000;
                    }
                }
            }

            $elapsed = microtime(true) - $started;
            sort($times);

            $results['paths'][] = [
                'path' => $path,
                'requests' => $runs * $concurrency,
                'succeeded' => $succeeded,
                'failed' => count($failures),
                'failure_statuses' => array_count_values($failures),
                'mean_ms' => $times ? round(array_sum($times) / count($times), 1) : null,
                'median_ms' => $times ? round($this->percentile($times, 50), 1) : null,
                'p95_ms' => $times ? round($this->percentile($times, 95), 1) : null,
                'max_ms' => $times ? round(end($times), 1) : null,
                'throughput_rps' => $elapsed > 0 ? round($succeeded / $elapsed, 2) : null,
            ];
        }

        $this->table(
            ['Path', 'Requests', 'Failed', 'Mean ms', 'Median ms', 'p95 ms', 'Max ms', 'Throughput req/s'],
            array_map(fn (array $p): array => [
                $p['path'], $p['requests'],
                $p['failed'].($p['failure_statuses'] ? ' ('.collect($p['failure_statuses'])->map(fn ($n, $s) => "{$s}×{$n}")->implode(', ').')' : ''),
                $p['mean_ms'] ?? '—', $p['median_ms'] ?? '—', $p['p95_ms'] ?? '—', $p['max_ms'] ?? '—', $p['throughput_rps'] ?? '—',
            ], $results['paths']),
        );
        $this->line(sprintf('  %s, %d round(s) of %d concurrent request(s) per path%s.', $base, $runs, $concurrency, $username ? ", signed in as {$username}" : ''));

        if ($path = $this->option('json')) {
            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0775, true);
            }

            file_put_contents($path, json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL);
            $this->info("Written to {$path}");
        }

        return collect($results['paths'])->sum('failed') > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** Signs in through the sign-in form, as a browser would; the session stays in the jar. */
    private function signIn(string $base, string $username, CookieJar $jar, int $timeout): bool
    {
        $file = (string) $this->option('password-file');

        if ($file !== '' && ! is_readable($file)) {
            $this->error("Cannot read the password file {$file}.");

            return false;
        }

        $password = $file !== ''
            ? rtrim(strtok((string) file_get_contents($file), "\n") ?: '', "\r")
            : (string) $this->secret("Password for {$username}");

        if ($password === '') {
            $this->error('No password given.');

            return false;
        }

        $form = $this->client($jar, $timeout)->get($base.'/login');

        if (! preg_match('/name="_token"\s+value="([^"]+)"/', $form->body(), $token)
            && ! preg_match('/<meta name="csrf-token" content="([^"]+)"/', $form->body(), $token)) {
            $this->error('The sign-in page carries no form token; is this a LUSOG site?');

            return false;
        }

        $response = $this->client($jar, $timeout)->asForm()->post($base.'/login', array_filter([
            '_token' => $token[1],
            'email' => $username,
            'password' => $password,
            'institution_id' => $this->option('school'),
        ], fn ($value) => $value !== null && $value !== ''));

        $location = (string) $response->header('Location');

        if (! $response->redirect() || preg_match('#/login/?$#', parse_url($location, PHP_URL_PATH) ?? '')) {
            $this->error("Could not sign in as {$username} (the site sent the sign-in page back).");

            return false;
        }

        return true;
    }

    private function client(CookieJar $jar, int $timeout)
    {
        return Http::withOptions(['cookies' => $jar])->withHeaders(self::BROWSER_HEADERS)->withoutRedirecting()->timeout($timeout);
    }

    /** Nearest-rank percentile of an ascending list. */
    private function percentile(array $sorted, int $p): float
    {
        $rank = (int) ceil($p / 100 * count($sorted));

        return (float) $sorted[max(0, min(count($sorted) - 1, $rank - 1))];
    }
}
