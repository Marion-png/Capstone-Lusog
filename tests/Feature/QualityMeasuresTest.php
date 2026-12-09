<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Institution;
use App\Models\ParentalConsentForm;
use App\Models\StudentHealthRecord;
use App\Support\AuditTrail;
use App\Support\ConsentReviewLog;
use App\Support\QualityMeasures;
use Carbon\CarbonImmutable;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The ISO/IEC 25010 measures (docs/iso25010-evaluation.md): `quality:measure`
 * computes them from the database without writing to it, and `quality:probe`
 * times a running site.
 */
class QualityMeasuresTest extends TestCase
{
    use RefreshDatabase;

    private Institution $school;

    private StudentHealthRecord $learner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->school = Institution::create(['name' => 'Test School', 'status' => 'active']);
        $this->learner = StudentHealthRecord::create([
            'student_id' => '900000000001',
            'institution_id' => $this->school->id,
            'school_year' => StudentHealthRecord::currentSchoolYear(),
            'section' => 'Grade 8 / Narra',
            'student_name' => 'Dela Paz, Mira',
            'student_details' => ['last_name' => 'Dela Paz', 'first_name' => 'Mira', 'grade_level' => 'Grade 8', 'section' => 'Narra'],
        ]);
    }

    private function upload(?array $review): ParentalConsentForm
    {
        return ParentalConsentForm::create([
            'student_health_record_id' => $this->learner->id,
            'program_type' => ParentalConsentForm::PROGRAM_HEALTH_SERVICES,
            'school_year' => StudentHealthRecord::currentSchoolYear(),
            'file_path' => 'consent/test.png',
            'file_original_name' => 'test.png',
            'uploaded_by_name' => 'Test Adviser',
            'scan_review' => $review,
        ]);
    }

    private static function entry(mixed $vlm, mixed $final): array
    {
        return ['vlm' => $vlm, 'final' => $final, 'edited' => $vlm !== null && $vlm !== $final];
    }

    #[Test]
    public function the_reader_is_scored_on_what_it_proposed_and_the_adviser_kept(): void
    {
        $c = ConsentReviewLog::CONSENTED;
        $x = ConsentReviewLog::EXCLUDED;
        $n = ConsentReviewLog::NOT_OFFERED;

        // Read right: answer, three services and a field, all kept.
        $this->upload([
            'services' => ['a' => self::entry($c, $c), 'b' => self::entry($c, $c), 'c' => self::entry($x, $x), 'iron' => self::entry($n, $n)],
            'fields' => ['consent_type' => self::entry('partial', 'partial'), 'allergy_food_detail' => self::entry('Shrimp', 'Shrimp')],
        ]);
        // Read wrong on one service and one field; one row left to the adviser;
        // one field it could not read at all.
        $this->upload([
            'services' => ['a' => self::entry($c, $x), 'b' => self::entry(ConsentReviewLog::CHECK, $c), 'c' => self::entry($c, $c)],
            'fields' => ['consent_type' => self::entry('full', 'full'), 'allergy_food_detail' => self::entry('', 'Peanuts'), 'other_illness_detail' => self::entry(null, 'Asthma')],
        ]);
        // An upload filed without a reading says nothing about the reader.
        $this->upload(null);

        $vlm = QualityMeasures::vlmCorrectness();

        $this->assertSame(2, $vlm['forms']);
        $this->assertSame(1, $vlm['forms_without_edit']);
        $this->assertSame(['proposed' => 2, 'correct' => 2], $vlm['answer']);
        // The system's own Not offered is not a reading; CHECK is an abstention.
        $this->assertSame(['proposed' => 5, 'correct' => 4, 'abstained' => 1], $vlm['services']);
        $this->assertSame(['proposed' => 2, 'correct' => 1], $vlm['fields']);
        $this->assertSame(['proposed' => 9, 'correct' => 7], $vlm['overall']);
    }

    #[Test]
    public function every_encrypted_value_is_classed_as_encrypted_plaintext_or_unopenable(): void
    {
        $clean = QualityMeasures::encryption([StudentHealthRecord::class]);
        $this->assertGreaterThan(0, $clean['encrypted']);
        $this->assertSame(0, $clean['plaintext']);
        $this->assertSame(0, $clean['unopenable']);
        $this->assertContains('student_name', array_column($clean['columns'], 'column'));

        $otherKey = new Encrypter(random_bytes(32), 'aes-256-cbc');
        DB::table('student_health_records')->insert([
            'student_id' => '900000000002', 'institution_id' => $this->school->id,
            'school_year' => StudentHealthRecord::currentSchoolYear(), 'section' => 'Grade 8 / Narra',
            'student_name' => 'Legacy, Plain', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('student_health_records')->insert([
            'student_id' => '900000000003', 'institution_id' => $this->school->id,
            'school_year' => StudentHealthRecord::currentSchoolYear(), 'section' => 'Grade 8 / Narra',
            'student_name' => $otherKey->encryptString('Lost, Key'), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $after = QualityMeasures::encryption([StudentHealthRecord::class]);
        $names = collect($after['columns'])->firstWhere('column', 'student_name');

        $this->assertSame(1, $names['encrypted']);
        $this->assertSame(1, $names['plaintext']);
        $this->assertSame(1, $names['unopenable']);
    }

    #[Test]
    public function the_audit_trail_is_measured_for_integrity_attribution_and_gaps(): void
    {
        $before = QualityMeasures::auditTrail();

        $this->withSession(['active_username' => 'nurse1', 'active_role' => 'school_nurse']);
        AuditTrail::record('viewed', 'StudentHealthRecord', $this->learner->id, 'Viewed a learner');
        AuditTrail::record('viewed', 'StudentHealthRecord', $this->learner->id, 'Viewed a learner');

        $after = QualityMeasures::auditTrail();

        $this->assertSame($before['entries'] + 2, $after['entries']);
        $this->assertSame($before['sealed'] + 2, $after['sealed']);
        $this->assertSame(0, $after['altered']);
        $this->assertSame(0, $after['missing_ids']);
        $this->assertNotNull($after['first_entry']);
    }

    /**
     * SAc-1-G: an entry naming nobody can never be rewritten, so the measure
     * also counts from a date on and says when the last such entry was made.
     */
    #[Test]
    public function audit_attribution_is_also_counted_from_a_date_on(): void
    {
        // setUp's own writes come from the console, so they name it.
        $since = CarbonImmutable::parse('2026-12-09', 'Asia/Manila')->startOfDay();
        $before = QualityMeasures::auditTrail($since);
        $this->assertNull($before['last_unattributed']);

        $entry = fn (string $at, ?string $role) => AuditLog::create([
            'actor_role' => $role, 'action' => 'updated', 'subject_type' => 'Account', 'created_at' => $at,
        ]);
        $entry('2026-11-02 14:44:00', null);
        $entry('2026-12-08 12:07:00', null);
        $entry('2026-12-09 01:00:00', 'console');
        $entry('2026-12-09 02:00:00', 'school_nurse');

        $audit = QualityMeasures::auditTrail($since);

        $this->assertSame($before['since_entries'] + 2, $audit['since_entries']);
        $this->assertSame($before['since_attributed'] + 2, $audit['since_attributed']);
        $this->assertSame($audit['since_entries'], $audit['since_attributed']);
        $this->assertStringStartsWith('2026-12-08T12:07:00', $audit['last_unattributed']);
        $this->assertSame($audit['entries'] - 2, $audit['attributed']);

        $this->artisan('quality:measure', ['--only' => ['audit'], '--since' => '2026-12-09'])
            ->expectsOutputToContain('Newest entry naming nobody: 2026-12-08T12:07:00')
            ->assertSuccessful();
    }

    #[Test]
    public function a_password_stored_any_way_but_bcrypt_or_argon_fails_the_run(): void
    {
        $account = fn (string $username, string $hash) => DB::table('accounts')->insert([
            'name' => 'Test', 'username' => $username, 'password_hash' => $hash, 'role' => 'class_adviser',
            'institution_id' => $this->school->id, 'school_name' => 'Test School', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $account('adviser1', Hash::make('secret-pass-1'));

        $this->assertSame(['accounts' => 1, 'strong' => 1, 'other' => 0, 'empty' => 0, 'algorithms' => ['bcrypt' => 1]], QualityMeasures::credentials());
        $this->artisan('quality:measure', ['--only' => ['credentials']])->assertSuccessful();

        $account('adviser2', md5('secret'));

        $this->assertSame(1, QualityMeasures::credentials()['other']);
        $this->artisan('quality:measure', ['--only' => ['credentials']])->assertFailed();
    }

    #[Test]
    public function the_measure_command_writes_nothing_to_the_database_and_saves_its_results(): void
    {
        $path = storage_path('framework/testing/quality-'.uniqid().'.json');
        $audit = AuditLog::query()->count();
        $forms = ParentalConsentForm::query()->count();

        $this->artisan('quality:measure', ['--json' => $path])
            ->expectsOutputToContain('FCr-1-G')
            ->expectsOutputToContain('SCo-2-G')
            ->assertSuccessful();

        $this->assertSame($audit, AuditLog::query()->count());
        $this->assertSame($forms, ParentalConsentForm::query()->count());

        $saved = json_decode((string) file_get_contents($path), true);
        @unlink($path);

        $this->assertSame(['measured_at', 'vlm', 'encryption', 'audit', 'credentials'], array_keys($saved));
        $this->assertSame(0, $saved['encryption']['plaintext']);
    }

    #[Test]
    public function the_probe_signs_in_through_the_form_and_counts_any_page_but_a_200_as_failed(): void
    {
        Http::fake([
            'https://lusog.test/login' => function (Request $request) {
                if ($request->method() === 'GET') {
                    return Http::response('<form><input type="hidden" name="_token" value="tok123"></form>');
                }

                return Http::response('', 302, ['Location' => 'https://lusog.test/dashboard/school-nurse']);
            },
            'https://lusog.test/dashboard/school-nurse' => Http::response('ok'),
            'https://lusog.test/dashboard/system-admin' => Http::response('', 302, ['Location' => 'https://lusog.test/login']),
        ]);

        $path = storage_path('framework/testing/probe-'.uniqid().'.json');

        $this->artisan('quality:probe', [
            'url' => 'https://lusog.test',
            '--username' => 'tester.nurse',
            '--school' => '60',
            '--path' => ['/dashboard/school-nurse', '/dashboard/system-admin'],
            '--runs' => 3,
            '--concurrency' => 2,
            '--json' => $path,
        ])->expectsQuestion('Password for tester.nurse', 'pw')->assertFailed();

        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && $r['_token'] === 'tok123' && $r['email'] === 'tester.nurse' && $r['password'] === 'pw' && $r['institution_id'] === '60');
        // Pages are asked for compressed, as a browser asks for them.
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/dashboard/school-nurse')
            && str_contains($r->header('Accept-Encoding')[0] ?? '', 'gzip'));

        $saved = json_decode((string) file_get_contents($path), true);
        @unlink($path);

        $this->assertTrue($saved['signed_in']);
        [$nurse, $admin] = $saved['paths'];
        $this->assertSame([6, 6, 0], [$nurse['requests'], $nurse['succeeded'], $nurse['failed']]);
        $this->assertSame([6, 0, 6, ['302' => 6]], [$admin['requests'], $admin['succeeded'], $admin['failed'], $admin['failure_statuses']]);
    }

    #[Test]
    public function uptime_counts_the_workflow_checks_and_joins_neighbouring_failures_into_one_outage(): void
    {
        $runs = fn (array $starts) => array_map(fn ($at) => ['run_started_at' => $at, 'created_at' => $at], $starts);

        Http::fake(function (Request $request) use ($runs) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $this->assertSame('2026-12-02..2026-12-31', $query['created']);

            [$total, $list] = match ($query['status']) {
                'success' => [994, []],
                // Two failures five minutes apart (one outage), one alone.
                'failure' => [3, $runs(['2026-12-05T02:00:10Z', '2026-12-05T02:05:12Z', '2026-12-20T09:30:00Z'])],
                'timed_out' => [0, []],
            };

            return Http::response(['total_count' => $total, 'workflow_runs' => $list]);
        });

        $path = storage_path('framework/testing/uptime-'.uniqid().'.json');
        $this->artisan('quality:uptime', ['--since' => '2026-12-02', '--until' => '2026-12-31', '--json' => $path])->assertSuccessful();

        $saved = json_decode((string) file_get_contents($path), true);
        @unlink($path);

        $this->assertSame([997, 994, 3, 2, 15, 7.5], [$saved['checks'], $saved['passed'], $saved['failed'], $saved['outages'], $saved['down_minutes'], $saved['mean_down_minutes']]);
        $this->assertEquals(99.7, $saved['availability']);
        $this->assertSame('2026-12-05 10:00:10', $saved['outage_list'][0]['from']);
    }

    #[Test]
    public function the_probe_stops_when_the_site_sends_the_sign_in_page_back(): void
    {
        Http::fake([
            'https://lusog.test/login' => function (Request $request) {
                return $request->method() === 'GET'
                    ? Http::response('<meta name="csrf-token" content="tok">')
                    : Http::response('', 302, ['Location' => 'https://lusog.test/login']);
            },
        ]);

        $this->artisan('quality:probe', ['url' => 'https://lusog.test', '--username' => 'tester.nurse'])
            ->expectsQuestion('Password for tester.nurse', 'wrong')
            ->expectsOutputToContain('Could not sign in as tester.nurse')
            ->assertFailed();
    }
}
