<?php

namespace App\Support;

use App\Models\StudentHealthRecord;

/**
 * The session roster (`school_health_card_records`) as it is stored between
 * requests: a reference to each learner instead of a copy of their record.
 *
 * The roster is the whole school — 900 learners at Sta. Ana, 2.7 MB once
 * encrypted — and a session is read and rewritten on every request, so every
 * signed-in page paid for reading, decrypting, re-encrypting and rewriting all
 * of it, whatever the page showed. Yet nearly every row in it is exactly the
 * row RosterCache builds from the database. So such a row is stored as its LRN
 * alone, under its own index, and rebuilt from RosterCache when the request
 * first reads the roster. The index is kept, never renumbered: the nurse's
 * Fill Medical Record links are keyed by it (StudentRosterSync).
 *
 * A row the database does not reproduce exactly is stored whole, as before.
 */
final class SessionRoster
{
    public const KEY = 'school_health_card_records';

    /** The stored form's session key. */
    public const STORED_KEY = '_school_health_card_refs';

    /**
     * The stored form of a roster, or null when nothing in it can be stored by
     * reference (then the roster is stored as it is).
     *
     * $readThisRequest says whether the roster was rebuilt from references in
     * this request. Otherwise a roster is only compared with a RosterCache
     * read the request has already made: a session that never read the
     * database roster is never made to read it just to be saved.
     *
     * @param  array<int|string, mixed>  $roster
     * @return array{institution: int, year: string, entries: array<int|string, string|array{0: mixed}>}|null
     */
    public static function compact(array $roster, mixed $institutionId, bool $readThisRequest): ?array
    {
        $institutionId = (int) $institutionId;

        if ($institutionId <= 0 || $roster === [] || ! SchemaCache::hasTable('student_health_records')) {
            return null;
        }

        $year = StudentHealthRecord::currentSchoolYear();

        if (! $readThisRequest && ! RosterCache::isRead($institutionId, $year)) {
            return null;
        }

        $fresh = RosterCache::get($institutionId, $year)['rows'];
        $entries = [];
        $references = 0;

        foreach ($roster as $index => $row) {
            $lrn = is_array($row) ? (string) ($row['lrn'] ?? '') : '';

            if ($lrn !== '' && isset($fresh[$lrn]) && $fresh[$lrn] === $row) {
                $entries[$index] = $lrn;
                $references++;
            } else {
                // Wrapped, so a stored row can never be mistaken for an LRN.
                $entries[$index] = [$row];
            }
        }

        return $references === 0 ? null : [
            'institution' => $institutionId,
            'year' => $year,
            'entries' => $entries,
        ];
    }

    /**
     * The roster a stored form stands for, in its original order and indexes.
     *
     * A reference is rebuilt from the year's roster as it is now, so a change
     * made since by anyone reaches this session too. A learner no longer
     * placed that year is dropped by index, exactly as StudentRosterSync drops
     * one. A stored form for another school than the session's yields only its
     * stored rows: references are never resolved against the wrong school.
     *
     * @return array<int|string, mixed>
     */
    public static function expand(mixed $stored, mixed $institutionId): array
    {
        if (! is_array($stored) || ! is_array($stored['entries'] ?? null)) {
            return [];
        }

        $sameSchool = (int) ($stored['institution'] ?? 0) === (int) $institutionId && (int) $institutionId > 0;
        $fresh = null;
        $roster = [];

        foreach ($stored['entries'] as $index => $entry) {
            if (is_array($entry)) {
                $roster[$index] = $entry[0] ?? null;

                continue;
            }

            if (! $sameSchool || ! is_string($entry)) {
                continue;
            }

            $fresh ??= RosterCache::get((int) $institutionId, (string) ($stored['year'] ?? '') ?: null)['rows'];

            if (isset($fresh[$entry])) {
                $roster[$index] = $fresh[$entry];
            }
        }

        return $roster;
    }
}
