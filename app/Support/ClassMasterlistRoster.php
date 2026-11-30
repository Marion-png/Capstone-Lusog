<?php

namespace App\Support;

use App\Models\StudentHealthRecord;

/**
 * The CLASS MASTERLIST filled with one class's learners.
 *
 * Who may read which class is the controller's question
 * (ClinicClassMasterlistController): the School Nurse any class of their
 * school, a class adviser their own section only. The form
 * itself is ClassMasterlistTemplate's, the same one an adviser fills by hand.
 * It reads the school's roster for the school year once
 * (StudentHealthRecord::rosterFor).
 *
 * The current year lists the learners still in the class — an archived
 * learner, or one who has left the section, is not on it. An earlier year is
 * read as it stood: every learner filed under the class that year, with how
 * their year ended (Promoted, Transferred out, ...) under REMARKS.
 *
 * A missing school reads nothing, never every school.
 */
final class ClassMasterlistRoster
{
    /**
     * The school years a masterlist can be read for: those on record, and the
     * current one.
     *
     * @return list<string>
     */
    public static function schoolYears(?int $institutionId): array
    {
        return SchoolHeadOverview::schoolYears($institutionId);
    }

    /**
     * Every class on the school's roll for the year, as the plain section
     * column stores it ("Grade 7 / Matiyaga"), in natural order.
     *
     * @return list<string>
     */
    public static function classes(?int $institutionId, ?string $schoolYear = null): array
    {
        $classes = [];

        foreach (self::records($institutionId, $schoolYear) as $record) {
            [$grade, $section] = self::split((string) $record->section);

            if ($grade !== '' && $section !== '') {
                $classes[$grade.' / '.$section] = true;
            }
        }

        $classes = array_keys($classes);
        usort($classes, 'strnatcasecmp');

        return $classes;
    }

    /**
     * The filled form for one class, or null when the school holds no such
     * class that year.
     *
     * @return array{rows: list<array{cells: list<string>, register: string}>, merges: list<array{0: int, 1: int, 2: int, 3: int}>, widths: list<int>, file_name: string, learners: int}|null
     */
    public static function template(?int $institutionId, string $schoolName, string $class, ?string $schoolYear = null): ?array
    {
        if (! in_array($class, self::classes($institutionId, $schoolYear), true)) {
            return null;
        }

        [$grade, $section] = self::split($class);
        $year = self::year($schoolYear);

        $bands = [
            ClassMasterlistTemplate::BANDS[0] => [],
            ClassMasterlistTemplate::BANDS[1] => [],
            ClassMasterlistTemplate::UNRECORDED_BAND => [],
        ];

        foreach (self::records($institutionId, $year) as $record) {
            if (self::split((string) $record->section) !== [$grade, $section]) {
                continue;
            }

            $band = match (FeedingBeneficiarySummary::sexOf($record)) {
                'Male' => ClassMasterlistTemplate::BANDS[0],
                'Female' => ClassMasterlistTemplate::BANDS[1],
                default => ClassMasterlistTemplate::UNRECORDED_BAND,
            };

            $bands[$band][] = self::learner($record);
        }

        foreach ($bands as $band => $learners) {
            usort($learners, static fn (array $a, array $b): int => strnatcasecmp($a['last'], $b['last'])
                ?: strnatcasecmp($a['first'], $b['first'])
                ?: strnatcasecmp($a['middle'], $b['middle']));
            $bands[$band] = $learners;
        }

        return ClassMasterlistTemplate::build(
            SchoolLetterhead::for($institutionId, $schoolName),
            ClassMasterlistTemplate::classLabel($grade, $section),
            $year,
            SchoolSignatories::classAdviser($institutionId, $grade, $section),
            $bands,
        ) + ['learners' => array_sum(array_map('count', $bands))];
    }

    /**
     * Every class's filled form for the year, in class order: the
     * all-sections download.
     *
     * @return array<string, array{rows: list<array{cells: list<string>, register: string}>, merges: list<array{0: int, 1: int, 2: int, 3: int}>, widths: list<int>, file_name: string, learners: int}>
     */
    public static function templates(?int $institutionId, string $schoolName, ?string $schoolYear = null): array
    {
        $templates = [];

        foreach (self::classes($institutionId, $schoolYear) as $class) {
            $template = self::template($institutionId, $schoolName, $class, $schoolYear);

            if ($template !== null) {
                $templates[$class] = $template;
            }
        }

        return $templates;
    }

    private static function year(?string $schoolYear): string
    {
        $year = trim((string) $schoolYear);

        return $year !== '' && SchoolYear::isValid($year) ? $year : StudentHealthRecord::currentSchoolYear();
    }

    /** @return iterable<StudentHealthRecord> */
    private static function records(?int $institutionId, ?string $schoolYear): iterable
    {
        if (! $institutionId || ! SchemaCache::hasTable('student_health_records')) {
            return [];
        }

        $year = self::year($schoolYear);
        $roster = StudentHealthRecord::rosterFor($institutionId, $year);

        // An earlier year is read as it stood, everyone filed under it.
        if ($year !== StudentHealthRecord::currentSchoolYear() || ! LearnerPlacement::supported()) {
            return $roster;
        }

        return $roster->filter(static fn (StudentHealthRecord $record): bool => LearnerPlacement::isOpen($record));
    }

    /** @return array{0: string, 1: string} */
    private static function split(string $class): array
    {
        $parts = explode(' / ', $class, 2);

        return [trim($parts[0]), trim($parts[1] ?? '')];
    }

    /**
     * The three name columns, the LRN and the remarks. The adviser's entry
     * keeps the name in parts; an older record has only "Last, First M." to
     * split. The remarks say how a learner's year ended, once it has.
     *
     * @return array{last: string, first: string, middle: string, lrn: string, remarks: string}
     */
    private static function learner(StudentHealthRecord $record): array
    {
        $details = is_array($record->student_details) ? $record->student_details : [];
        $last = trim((string) ($details['last_name'] ?? ''));
        $first = trim((string) ($details['first_name'] ?? ''));
        $middle = trim((string) ($details['middle_name'] ?? ''));

        if ($last === '' && $first === '') {
            $parts = explode(',', (string) $record->student_name, 2);
            $last = trim($parts[0]);
            $first = trim($parts[1] ?? '');
        }

        return [
            'last' => $last,
            'first' => $first,
            'middle' => $middle,
            'lrn' => (string) $record->student_id,
            'remarks' => LearnerPlacement::endStatusLabel($record->end_status ?? null),
        ];
    }
}
