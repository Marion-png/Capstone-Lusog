<?php

namespace Tests\Feature;

use App\Models\Institution;
use App\Models\StudentHealthRecord;
use App\Session\EncryptedRosterStore;
use App\Session\RosterStore;
use App\Support\RequestMemo;
use App\Support\RosterCache;
use App\Support\SessionRoster;
use App\Support\StudentRosterSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The session roster is stored by reference (App\Support\SessionRoster): a
 * saved session holds each learner's LRN under their index, not their record,
 * and the next request rebuilds the rows from the database (RosterCache).
 * These guard what that must never change: the indexes the nurse's Fill
 * Medical Record links are keyed by, the database being the source of truth,
 * rows the database does not hold, and one school's references never being
 * read under another school.
 */
class SessionRosterByReferenceTest extends TestCase
{
    use RefreshDatabase;

    private Institution $school;

    private ArraySessionHandler $handler;

    protected function setUp(): void
    {
        parent::setUp();

        $this->school = Institution::create(['name' => 'Roster Reference High School', 'status' => 'active']);
        $this->handler = new ArraySessionHandler(120);
    }

    protected function tearDown(): void
    {
        RosterCache::resolveStampUsing(null);

        parent::tearDown();
    }

    public function test_a_saved_session_holds_references_not_the_learners_records(): void
    {
        $this->learner('900000000001', 'Bantayan', 'Liza');
        $this->learner('900000000002', 'Cabrera', 'Mateo');

        $store = $this->signedIn();
        $before = $store->get(SessionRoster::KEY);
        $store->save();

        $saved = $this->savedAttributes($store);

        $this->assertArrayNotHasKey(SessionRoster::KEY, $saved);
        $this->assertSame(['900000000001', '900000000002'], array_values($saved[SessionRoster::STORED_KEY]['entries']));
        $this->assertStringNotContainsString('Bantayan', serialize($saved));
        $this->assertCount(2, $before);
        // The request that saved it still reads the roster it built.
        $this->assertSame($before, $store->get(SessionRoster::KEY));
    }

    public function test_the_next_request_rebuilds_the_same_rows_under_the_same_indexes(): void
    {
        $this->learner('900000000001', 'Bantayan', 'Liza');
        $this->learner('900000000002', 'Cabrera', 'Mateo');

        $store = $this->signedIn();
        $roster = $store->get(SessionRoster::KEY);
        $store->save();

        $this->assertSame($roster, $this->nextRequest($store)->get(SessionRoster::KEY));
    }

    public function test_a_change_made_since_reaches_the_rebuilt_roster(): void
    {
        $record = $this->learner('900000000001', 'Bantayan', 'Liza');

        $store = $this->signedIn();
        $store->save();

        $record->student_details = array_merge($record->student_details, ['first_name' => 'Eliza']);
        $record->save();

        $row = array_values($this->nextRequest($store)->get(SessionRoster::KEY))[0];
        $this->assertSame('Eliza', $row['first_name']);
    }

    public function test_a_learner_no_longer_placed_is_dropped_without_renumbering_the_rest(): void
    {
        $this->learner('900000000001', 'Bantayan', 'Liza');
        $middle = $this->learner('900000000002', 'Cabrera', 'Mateo');
        $this->learner('900000000003', 'Dimaculangan', 'Rosa');

        $store = $this->signedIn();
        $indexOfRosa = array_search('900000000003', array_column($store->get(SessionRoster::KEY), 'lrn', null), true);
        $store->save();

        $middle->archived_at = now();
        $middle->save();

        $roster = $this->nextRequest($store)->get(SessionRoster::KEY);
        $this->assertSame([0, 2], array_keys($roster));
        $this->assertSame('900000000003', $roster[$indexOfRosa]['lrn']);
    }

    public function test_a_row_the_database_does_not_hold_is_stored_whole(): void
    {
        $this->learner('900000000001', 'Bantayan', 'Liza');

        $store = $this->signedIn();
        $roster = $store->get(SessionRoster::KEY);
        $roster[] = ['lrn' => '900000000099', 'last_name' => 'Session', 'first_name' => 'Only'];
        $store->put(SessionRoster::KEY, $roster);
        StudentRosterSync::syncToSession($this->requestFor($store));
        $store->save();

        $entries = $this->savedAttributes($store)[SessionRoster::STORED_KEY]['entries'];
        $this->assertSame('900000000001', $entries[0]);
        $this->assertSame([['lrn' => '900000000099', 'last_name' => 'Session', 'first_name' => 'Only']], $entries[1]);

        $this->assertSame('Only', $this->nextRequest($store)->get(SessionRoster::KEY)[1]['first_name']);
    }

    public function test_references_are_never_resolved_under_another_school(): void
    {
        $this->learner('900000000001', 'Bantayan', 'Liza');
        $other = Institution::create(['name' => 'Another High School', 'status' => 'active']);
        StudentHealthRecord::create([
            'institution_id' => $other->id,
            'school_year' => StudentHealthRecord::currentSchoolYear(),
            'student_id' => '900000000001',
            'student_name' => 'Elsewhere, Same Lrn',
            'section' => 'Grade 8 / Dove',
            'student_details' => ['last_name' => 'Elsewhere', 'first_name' => 'Same Lrn', 'grade_level' => 'Grade 8', 'section' => 'Dove'],
        ]);

        $store = $this->signedIn();
        $store->save();

        $next = $this->nextRequest($store, start: false);
        $next->start();
        $next->put('active_institution_id', $other->id);

        $this->assertSame([], $next->get(SessionRoster::KEY));
    }

    public function test_a_request_that_never_reads_the_roster_never_rebuilds_it(): void
    {
        $this->learner('900000000001', 'Bantayan', 'Liza');

        $store = $this->signedIn();
        $store->save();
        $stored = $this->savedAttributes($store)[SessionRoster::STORED_KEY];

        $reads = 0;
        DB::listen(function ($query) use (&$reads): void {
            if (str_contains($query->sql, 'student_health_records')) {
                $reads++;
            }
        });

        $next = $this->nextRequest($store);
        $next->get('active_role');
        $next->put('flash_note', 'hello');
        $next->save();

        $this->assertSame(0, $reads);
        $this->assertSame($stored, $this->savedAttributes($next)[SessionRoster::STORED_KEY]);
    }

    public function test_forgetting_the_roster_forgets_its_references(): void
    {
        $this->learner('900000000001', 'Bantayan', 'Liza');

        $store = $this->signedIn();
        $store->save();

        $next = $this->nextRequest($store);
        $next->forget(SessionRoster::KEY);
        $next->save();

        $saved = $this->savedAttributes($next);
        $this->assertArrayNotHasKey(SessionRoster::KEY, $saved);
        $this->assertArrayNotHasKey(SessionRoster::STORED_KEY, $saved);
    }

    public function test_the_encrypted_store_stores_the_roster_by_reference_too(): void
    {
        $this->learner('900000000001', 'Bantayan', 'Liza');

        $store = new EncryptedRosterStore('test', $this->handler, $this->app['encrypter']);
        $store->start();
        $store->put('active_institution_id', $this->school->id);
        StudentRosterSync::syncToSession($this->requestFor($store));
        $roster = $store->get(SessionRoster::KEY);
        $store->save();

        $next = new EncryptedRosterStore('test', $this->handler, $this->app['encrypter'], $store->getId());
        $next->start();

        $this->assertSame($roster, $next->get(SessionRoster::KEY));
        $this->assertLessThan(2000, strlen($this->handler->read($store->getId())));
    }

    public function test_the_built_roster_is_read_back_while_its_stamp_holds_and_rebuilt_when_it_moves(): void
    {
        config(['cache.stores.roster' => ['driver' => 'array', 'serialize' => true]]);
        $this->learner('900000000001', 'Bantayan', 'Liza');

        $stamp = 'one';
        RosterCache::resolveStampUsing(function () use (&$stamp) {
            return $stamp;
        });

        $reads = 0;
        DB::listen(function ($query) use (&$reads): void {
            if (str_starts_with($query->sql, 'select * from "student_health_records"')) {
                $reads++;
            }
        });

        $first = RosterCache::get($this->school->id);
        RequestMemo::flush();
        $again = RosterCache::get($this->school->id);
        $this->assertSame(1, $reads, 'An unchanged stamp reads the stored roster back.');
        $this->assertSame($first, $again);

        // Stored encrypted, like every other value at rest.
        $this->assertStringNotContainsString('Bantayan', serialize(Cache::store('roster')->get('roster:v1:'.$this->school->id.':'.StudentHealthRecord::currentSchoolYear())));

        $this->learner('900000000002', 'Cabrera', 'Mateo');
        $stamp = 'two';
        RequestMemo::flush();
        $this->assertCount(2, RosterCache::get($this->school->id)['rows']);
        $this->assertSame(2, $reads);
    }

    public function test_a_write_in_the_request_forgets_the_roster_it_had_read(): void
    {
        $record = $this->learner('900000000001', 'Bantayan', 'Liza');
        $this->assertCount(1, RosterCache::get($this->school->id)['rows']);
        $this->assertTrue(RosterCache::isRead($this->school->id));

        $record->section = 'Grade 8 / Lark';
        $record->save();

        $this->assertFalse(RosterCache::isRead($this->school->id));
    }

    private function learner(string $lrn, string $last, string $first): StudentHealthRecord
    {
        return StudentHealthRecord::create([
            'institution_id' => $this->school->id,
            'school_year' => StudentHealthRecord::currentSchoolYear(),
            'student_id' => $lrn,
            'student_name' => "{$last}, {$first}",
            'school_name' => $this->school->name,
            'section' => 'Grade 8 / Dove',
            'student_details' => [
                'last_name' => $last,
                'first_name' => $first,
                'grade_level' => 'Grade 8',
                'section' => 'Dove',
                'gender' => 'Female',
            ],
        ]);
    }

    /** A started session for this school's nurse, its roster synced as a page would. */
    private function signedIn(): RosterStore
    {
        $store = new RosterStore('test', $this->handler);
        $store->start();
        $store->put([
            'active_role' => 'school_nurse',
            'active_username' => 'nurse.reference',
            'active_institution_id' => $this->school->id,
        ]);

        StudentRosterSync::syncToSession($this->requestFor($store));

        return $store;
    }

    /** The same session, loaded afresh from what was saved, as the next request loads it. */
    private function nextRequest(RosterStore $store, bool $start = true): RosterStore
    {
        RequestMemo::flush();

        $next = new RosterStore('test', $this->handler, $store->getId());

        if ($start) {
            $next->start();
        }

        return $next;
    }

    private function requestFor(RosterStore|EncryptedRosterStore $store): Request
    {
        $request = Request::create('/');
        $request->setLaravelSession($store);

        return $request;
    }

    /** @return array<string, mixed> */
    private function savedAttributes(RosterStore $store): array
    {
        return unserialize($this->handler->read($store->getId()));
    }
}
