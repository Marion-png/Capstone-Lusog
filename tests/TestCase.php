<?php

namespace Tests;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    /**
     * Tests run on the in-memory database and nowhere else.
     *
     * RefreshDatabase drops every table before it migrates. On 8 December 2026
     * a test run started from inside an artisan command inherited DB_URL from
     * the .env file that command had loaded (phpunit.xml's blank DB_URL does
     * not override a variable already set), and it dropped the Railway
     * database. So before any trait can touch a database, the application the
     * test boots is checked: anything but in-memory SQLite stops the run.
     */
    public function createApplication()
    {
        $app = parent::createApplication();

        $name = $app['config']->get('database.default');
        $connection = (array) $app['config']->get("database.connections.{$name}", []);

        if (($connection['driver'] ?? null) !== 'sqlite'
            || ($connection['database'] ?? null) !== ':memory:'
            || trim((string) ($connection['url'] ?? '')) !== '') {
            fwrite(STDERR, PHP_EOL."Refusing to run tests: the database is not in-memory SQLite (connection '{$name}'). Tests drop every table; they must never reach Railway.".PHP_EOL);
            exit(1);
        }

        return $app;
    }

    /**
     * Every test runs on the same weekday.
     *
     * The feeding programme has no session on a Saturday or a Sunday, so a suite
     * that reads `now()` as "today" answers differently depending on the day it
     * is run: a test recording today's attendance passes Monday to Friday and
     * fails at the weekend, and one that marks `now()->subDay()` counts two
     * feeding days midweek and one on a Monday. Neither is a real defect, and a
     * suite that goes red on Saturdays teaches people to ignore it.
     *
     * The clock is pinned to the Friday of the current week, so "today" is
     * always a feeding day and the four days behind it are too — which is the
     * span the fixtures reach back over. It stays inside the current week on
     * purpose: the school year is derived from the clock, and a fixed absolute
     * date would quietly freeze the suite in one school year forever.
     */
    protected function setUp(): void
    {
        parent::setUp();

        // No test reaches a real provider: a request nobody faked fails at
        // once, which every client here reads as "unavailable".
        Http::preventStrayRequests();

        Carbon::setTestNow(
            Carbon::now()->startOfWeek(Carbon::MONDAY)->addDays(4)->setTime(9, 0)
        );
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }
}
