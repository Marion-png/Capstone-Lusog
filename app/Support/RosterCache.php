<?php

namespace App\Support;

use App\Models\StudentHealthRecord;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A school's roster for one school year, decrypted and shaped once per change
 * to its records, and kept encrypted between requests.
 *
 * Every column worth reading on a learner is encrypted one value at a time, so
 * reading the roll of a 900-learner school is some fifteen thousand separate
 * decryptions, plus a nutritional classification per learner: most of a second
 * of processor time. Every clinic page paid that on every load, to rebuild a
 * session roster that had usually not changed since the last load.
 *
 * The built roster is stored as ONE encrypted blob (APP_KEY, like every other
 * value at rest), under a stamp of the records it was built from. A request
 * whose stamp matches reads the blob back — one decryption of the whole roll —
 * instead of rebuilding it.
 *
 * The stamp is the row count, the sum of the rows' `xmin` and the largest id,
 * for the school and year. Postgres gives every row a write produces the id of
 * the transaction that wrote it, and transaction ids only grow, so any insert,
 * update or delete moves the stamp — whatever clock the writer had and whether
 * or not it touched `updated_at`. Read before the rows, so the rows built are
 * never older than the stamp they are filed under. A connection that is not
 * Postgres (the test suite's SQLite) has no stamp, and the roster is built
 * fresh every time, exactly as before.
 *
 * Within a request the result is memoized; a write to a learner's record
 * forgets it (StudentHealthRecord's model events).
 */
final class RosterCache
{
    /** Bumped whenever the shape of a built roster changes. */
    private const VERSION = 1;

    /** Under the rosterFor() prefix, so whatever forgets that forgets this too. */
    private const MEMO = 'student_health_records:roster-cache:';

    /** @var (Closure(int, string): ?string)|null */
    private static ?Closure $stampResolver = null;

    /**
     * @return array{
     *     rows: array<string, array<string, mixed>>,
     *     left: array<string, true>,
     *     learners: list<array{name: string, section: string, sex: string}>
     * }
     *   rows: the session-roster row of each learner still placed this year, by
     *   LRN, in the order the records were read; left: LRNs whose record for the
     *   year is closed (promoted, retained or archived); learners: name, section
     *   and sex of every record for the year, for matching typed names to people.
     */
    public static function get(int $institutionId, ?string $schoolYear = null): array
    {
        $year = $schoolYear ?: StudentHealthRecord::currentSchoolYear();

        return RequestMemo::remember(self::MEMO.$institutionId.':'.$year, function () use ($institutionId, $year): array {
            $stamp = self::stamp($institutionId, $year);
            $key = 'roster:v'.self::VERSION.':'.$institutionId.':'.$year;

            if ($stamp !== null && ($stored = self::read($key, $stamp)) !== null) {
                return $stored;
            }

            // Filed under a stamp, the rows must be read after it — never taken
            // from a rosterFor() read made earlier in the request, which another
            // user's write may already have overtaken.
            $built = self::build($institutionId, $year, fresh: $stamp !== null);

            if ($stamp !== null) {
                self::write($key, $stamp, $built);
            }

            return $built;
        });
    }

    /** Whether this request has already read the roster for that school and year. */
    public static function isRead(int $institutionId, ?string $schoolYear = null): bool
    {
        return RequestMemo::has(self::MEMO.$institutionId.':'.($schoolYear ?: StudentHealthRecord::currentSchoolYear()));
    }

    /** Called on every write to a learner's record: the next read in this request re-checks. */
    public static function forget(): void
    {
        RequestMemo::forgetPrefix(self::MEMO);
    }

    /**
     * For tests, which run on SQLite: stand in for the Postgres stamp.
     *
     * @param  (Closure(int, string): ?string)|null  $resolver
     */
    public static function resolveStampUsing(?Closure $resolver): void
    {
        self::$stampResolver = $resolver;
    }

    private static function stamp(int $institutionId, string $year): ?string
    {
        if (self::$stampResolver !== null) {
            return (self::$stampResolver)($institutionId, $year);
        }

        if (DB::connection()->getDriverName() !== 'pgsql') {
            return null;
        }

        try {
            $row = DB::selectOne(
                'select count(*) as n, coalesce(sum((xmin::text)::bigint), 0) as x, coalesce(max(id), 0) as m '
                .'from student_health_records where institution_id = ? and school_year = ?',
                [$institutionId, $year]
            );
        } catch (Throwable) {
            return null;
        }

        return $row === null ? null : $row->n.':'.$row->x.':'.$row->m;
    }

    /**
     * @return array{rows: array<string, array<string, mixed>>, left: array<string, true>, learners: list<array{name: string, section: string, sex: string}>}
     */
    private static function build(int $institutionId, string $year, bool $fresh): array
    {
        $rows = [];
        $left = [];
        $learners = [];
        $seen = [];

        $records = $fresh
            ? StudentHealthRecord::query()->where('institution_id', $institutionId)->forCurrentSchoolYear($year)->get()
            : StudentHealthRecord::rosterFor($institutionId, $year);

        foreach ($records as $record) {
            $learners[] = [
                'name' => (string) $record->student_name,
                'section' => (string) $record->section,
                'sex' => FeedingBeneficiarySummary::sexOf($record),
            ];

            $lrn = (string) $record->student_id;
            if ($lrn === '' || isset($seen[$lrn])) {
                continue;
            }
            $seen[$lrn] = true;

            // A learner who has left their section this school year — closed
            // out as promoted or retained, or archived — is in no section's
            // roster any more (StudentRosterSync).
            if (! LearnerPlacement::isOpen($record)) {
                $left[$lrn] = true;

                continue;
            }

            $rows[$lrn] = StudentRosterSync::rowFor($record, $lrn);
        }

        return ['rows' => $rows, 'left' => $left, 'learners' => $learners];
    }

    private static function read(string $key, string $stamp): ?array
    {
        try {
            $entry = self::store()->get($key);

            if (! is_array($entry) || ($entry['stamp'] ?? null) !== $stamp || ! is_string($entry['payload'] ?? null)) {
                return null;
            }

            $roster = unserialize(Crypt::decryptString($entry['payload']), ['allowed_classes' => false]);
        } catch (Throwable) {
            return null;
        }

        return is_array($roster) && isset($roster['rows'], $roster['left'], $roster['learners']) ? $roster : null;
    }

    private static function write(string $key, string $stamp, array $roster): void
    {
        try {
            self::store()->put($key, [
                'stamp' => $stamp,
                'payload' => Crypt::encryptString(serialize($roster)),
            ], now()->addDay());
        } catch (Throwable) {
            // A cache that cannot be written costs speed, never correctness.
        }
    }

    private static function store()
    {
        return Cache::store('roster');
    }
}
