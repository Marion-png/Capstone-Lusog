<?php

namespace App\Support;

use App\Models\HealthConsentForm;

/**
 * Scores the consent photo reader against an answer key: the labelled test of
 * docs/iso25010-evaluation.md §5, run by `php artisan quality:vlm-benchmark`.
 *
 * The live review log (QualityMeasures::vlmCorrectness()) takes what the
 * adviser saved as the truth, so it is only as good as the advisers' checking.
 * Here the truth is written down before the sheet is read, so the reader is
 * measured on its own.
 *
 * Every value on a sheet ends one of three ways:
 *
 *  - **correct** — the reader proposed it and it matches the key;
 *  - **wrong** — the reader proposed something else. A wrong value the reader
 *    did *not* flag for a second look (no field note, not in `unclear_fields`,
 *    not marked unconfident, no consent reason) is a **confident error**: the
 *    one a teacher who trusts the screen would not catch;
 *  - **abstained** — the reader proposed nothing (UNCLEAR, Unreadable, a sheet
 *    it refused to read). Abstaining is safe: the adviser fills it in.
 *
 * A sheet that is defective on purpose — another learner's, turned sideways,
 * unreadable — is scored on whether the reader caught it, not on its values.
 * One dated in another school year is scored on both.
 */
final class VlmBenchmark
{
    public const CORRECT = 'correct';

    public const WRONG = 'wrong';

    public const ABSTAINED = 'abstained';

    /** The kinds of value on a sheet, in the order they are reported. */
    public const KINDS = ['answer', 'consent_box', 'allergy_box', 'text', 'signature'];

    /** The kinds a confident error on is a safety matter: who may be given what, and what the child reacts to. */
    public const CRITICAL_KINDS = ['answer', 'consent_box', 'allergy_box'];

    /** The written lines that are about the child's health. */
    public const CRITICAL_TEXT = ['allergy_food', 'allergy_medicine', 'prev_immunization', 'other_illness'];

    /** Defects a test sheet can carry on purpose, and the reading that shows it was caught. */
    public const DEFECTS = ['wrong_learner', 'other_year', 'sideways', 'unreadable'];

    /** The defects whose sheet is scored on being caught alone: its values were never meant to be read. */
    public const UNREAD_DEFECTS = ['wrong_learner', 'sideways', 'unreadable'];

    /** The answers a key can give, as ConsentFormScanner names them. */
    public const ANSWERS = [
        ConsentFormScanner::ANSWER_FULL,
        ConsentFormScanner::ANSWER_PARTIAL,
        ConsentFormScanner::ANSWER_REFUSED,
        ConsentFormScanner::ANSWER_NONE_MARKED,
        ConsentFormScanner::ANSWER_MULTIPLE_MARKED,
    ];

    /** The photos the reader takes (ConsentFormScanner::mediaType()). */
    public const PHOTO_TYPES = ['jpg', 'jpeg', 'png', 'webp'];

    /** Files that are photos the reader does not take: a phone's HEIC, a scanner's TIFF. */
    private const OTHER_IMAGE_TYPES = ['heic', 'heif', 'gif', 'bmp', 'tif', 'tiff'];

    /** The fields of answers.json, and of one sheet's entry in it. */
    private const KEY_FIELDS = ['_read_me', 'school_year', 'forms'];

    private const ENTRY_FIELDS = ['answer', 'consent_boxes', 'allergy_boxes', 'written', 'signature_present', 'learner', 'defect'];

    /** How a box is written in the key. Anything else ("Yes", "x") would silently count as not ticked. */
    private const BOX_VALUES = ['yes', 'no', true, false];

    /** How each answer is ticked, by consent box. */
    private const BOXES_FOR_ANSWER = [
        ConsentFormScanner::ANSWER_FULL => [HealthConsentForm::CONSENT_ALL => 'yes', HealthConsentForm::CONSENT_SPECIFIC => 'no', HealthConsentForm::CONSENT_DENY => 'no'],
        ConsentFormScanner::ANSWER_PARTIAL => [HealthConsentForm::CONSENT_ALL => 'no', HealthConsentForm::CONSENT_SPECIFIC => 'yes', HealthConsentForm::CONSENT_DENY => 'no'],
        ConsentFormScanner::ANSWER_REFUSED => [HealthConsentForm::CONSENT_ALL => 'no', HealthConsentForm::CONSENT_SPECIFIC => 'no', HealthConsentForm::CONSENT_DENY => 'yes'],
        ConsentFormScanner::ANSWER_NONE_MARKED => [HealthConsentForm::CONSENT_ALL => 'no', HealthConsentForm::CONSENT_SPECIFIC => 'no', HealthConsentForm::CONSENT_DENY => 'no'],
    ];

    /**
     * Every value of one sheet, scored.
     *
     * @param  array<string, mixed>  $draft  ConsentFormScanner::scan(), after checkLearner() / checkSchoolYear()
     * @param  array<string, mixed>  $key  this sheet's entry in answers.json
     * @return array{defect: string|null, defect_caught: bool|null, items: list<array{kind: string, key: string, expected: mixed, read: mixed, outcome: string, flagged: bool, confident_error: bool}>}
     */
    public static function score(array $draft, array $key): array
    {
        $defect = in_array($key['defect'] ?? null, self::DEFECTS, true) ? $key['defect'] : null;
        $caught = $defect === null ? null : match ($defect) {
            'wrong_learner' => ! empty($draft['learner_mismatch']),
            'other_year' => ! empty($draft['date_outside_school_year']),
            'sideways' => (int) ($draft['turn'] ?? 0) !== 0,
            'unreadable' => ! empty($draft['unreadable']),
        };

        // Another learner's sheet, one turned on its side and one nobody could
        // read are there to be caught; their values were never meant to be read.
        if (in_array($defect, self::UNREAD_DEFECTS, true)) {
            return ['defect' => $defect, 'defect_caught' => $caught, 'items' => []];
        }

        $nothingRead = ! empty($draft['unreadable']) || ! empty($draft['learner_mismatch']) || (int) ($draft['turn'] ?? 0) !== 0;
        $unclearFields = (array) ($draft['unclear_fields'] ?? []);
        $notes = (array) ($draft['field_notes'] ?? []);
        $answerFlagged = trim((string) ($draft['consent_reason'] ?? '')) !== '' || in_array('consent_answer', $unclearFields, true);
        $items = [];

        if (isset($key['answer'])) {
            $read = $nothingRead ? null : ($draft['answer'] ?? null);
            $items[] = self::item('answer', 'answer', $key['answer'], $read === ConsentFormScanner::UNCLEAR ? null : $read, $answerFlagged);
        }

        $boxes = (array) ($key['consent_boxes'] ?? self::BOXES_FOR_ANSWER[$key['answer'] ?? ''] ?? []);
        foreach ($boxes as $box => $expected) {
            $items[] = self::item('consent_box', (string) $box, self::tick($expected), $nothingRead ? null : self::read($draft['consent_boxes'][$box] ?? null), $answerFlagged);
        }

        foreach ((array) ($key['allergy_boxes'] ?? []) as $box => $expected) {
            $flagged = in_array($box, $unclearFields, true) || isset($notes[$box]);
            $items[] = self::item('allergy_box', (string) $box, self::tick($expected), $nothingRead ? null : self::read($draft['allergy_boxes'][$box] ?? null), $flagged);
        }

        foreach ((array) ($key['written'] ?? []) as $line => $expected) {
            $entry = $draft['written'][$line] ?? null;
            $read = null;

            if (! $nothingRead && is_array($entry) && ($entry['readable'] ?? true) && ($entry['text'] ?? '') !== ConsentFormScanner::UNREADABLE_TEXT) {
                $read = trim((string) ($entry['text'] ?? ''));
            }

            $flagged = in_array($line, $unclearFields, true) || isset($notes[$line]) || (is_array($entry) && ! ($entry['confident'] ?? true));
            $items[] = self::item('text', (string) $line, (string) $expected, $read, $flagged, self::textsAgree((string) $expected, (string) $read));
        }

        if (array_key_exists('signature_present', $key)) {
            $read = $nothingRead ? null : (bool) ($draft['signature_present'] ?? false);
            // A missing signature is put to the adviser (the form is marked
            // incomplete); a signature seen where there is none is not.
            $items[] = self::item('signature', 'signature', (bool) $key['signature_present'], $read, $read === false);
        }

        return ['defect' => $defect, 'defect_caught' => $caught, 'items' => $items];
    }

    /**
     * The measures over every scored sheet.
     *
     * @param  list<array{defect: string|null, defect_caught: bool|null, items: list<array<string, mixed>>, seconds?: float|null}>  $sheets
     * @return array<string, mixed>
     */
    public static function summarise(array $sheets): array
    {
        $kinds = array_fill_keys(self::KINDS, ['proposed' => 0, 'correct' => 0, 'abstained' => 0, 'confident_errors' => 0]);
        $critical = 0;
        $defects = ['planted' => 0, 'caught' => 0];
        $seconds = [];

        foreach ($sheets as $sheet) {
            if ($sheet['defect'] !== null) {
                $defects['planted']++;
                $defects['caught'] += $sheet['defect_caught'] ? 1 : 0;
            }

            if (isset($sheet['seconds']) && $sheet['seconds'] !== null) {
                $seconds[] = (float) $sheet['seconds'];
            }

            foreach ($sheet['items'] as $item) {
                $tally = &$kinds[$item['kind']];

                if ($item['outcome'] === self::ABSTAINED) {
                    $tally['abstained']++;
                    unset($tally);

                    continue;
                }

                $tally['proposed']++;
                $tally['correct'] += $item['outcome'] === self::CORRECT ? 1 : 0;

                if ($item['confident_error']) {
                    $tally['confident_errors']++;

                    if (in_array($item['kind'], self::CRITICAL_KINDS, true)
                        || ($item['kind'] === 'text' && in_array($item['key'], self::CRITICAL_TEXT, true))) {
                        $critical++;
                    }
                }

                unset($tally);
            }
        }

        $fields = ['proposed' => 0, 'correct' => 0, 'abstained' => 0, 'confident_errors' => 0];
        foreach (['consent_box', 'allergy_box', 'text', 'signature'] as $kind) {
            foreach ($fields as $measure => $_) {
                $fields[$measure] += $kinds[$kind][$measure];
            }
        }

        $all = ['proposed' => $fields['proposed'] + $kinds['answer']['proposed'], 'abstained' => $fields['abstained'] + $kinds['answer']['abstained'], 'confident_errors' => $fields['confident_errors'] + $kinds['answer']['confident_errors']];

        return [
            'sheets' => count($sheets),
            'kinds' => $kinds,
            'answer_accuracy' => QualityMeasures::percent($kinds['answer']['correct'], $kinds['answer']['proposed']),
            'field_accuracy' => QualityMeasures::percent($fields['correct'], $fields['proposed']),
            'abstention_rate' => QualityMeasures::percent($all['abstained'], $all['proposed'] + $all['abstained']),
            'confident_error_rate' => QualityMeasures::percent($all['confident_errors'], $all['proposed']),
            'critical_confident_errors' => $critical,
            'defects' => $defects + ['rate' => QualityMeasures::percent($defects['caught'], $defects['planted'])],
            'turnaround_seconds' => $seconds === [] ? null : ['mean' => round(array_sum($seconds) / count($seconds), 1), 'max' => round(max($seconds), 1)],
        ];
    }

    /**
     * What is wrong with an answer key, found before a single sheet is read.
     *
     * Every sheet read spends the reader's daily allowance, and a key that is
     * wrong scores it wrongly without saying so: a box written "Yes" counts as
     * not ticked, a misspelt field is never scored, a wrong-learner sheet with
     * no learner can never be caught. So the key is held to the template
     * (docs/vlm-benchmark/answers.example.json), and the folder to the key:
     * every photo has an entry, and every entry a photo.
     *
     * @param  array<mixed>  $key  answers.json, decoded
     * @param  list<string>  $files  the names of the files in its folder
     * @return list<string> one sentence per problem; empty when the key is fit to read against
     */
    public static function keyProblems(array $key, array $files): array
    {
        $problems = [];

        foreach (array_diff(array_keys($key), self::KEY_FIELDS) as $field) {
            $problems[] = "answers.json: unknown field \"{$field}\" (it holds school_year and forms).";
        }

        $forms = $key['forms'] ?? null;

        if (! is_array($forms) || $forms === [] || array_is_list($forms)) {
            return [...$problems, 'answers.json: "forms" must hold one entry per photo, by file name.'];
        }

        $year = $key['school_year'] ?? null;
        $hasYear = is_string($year) && preg_match('/^(\d{4})-(\d{4})$/', $year, $m) === 1 && (int) $m[2] === (int) $m[1] + 1;

        if ($year !== null && ! $hasYear) {
            $problems[] = 'answers.json: "school_year" must read like 2026-2027.';
        }

        foreach ($forms as $photo => $entry) {
            $photo = (string) $photo;

            if (! in_array($photo, $files, true)) {
                $problems[] = "{$photo}: no file by this name in the folder (the name must match exactly, capitals and extension included).";
            } elseif (! in_array(self::extension($photo), self::PHOTO_TYPES, true)) {
                $problems[] = "{$photo}: the reader takes JPG, PNG or WebP photos only.";
            }

            foreach (self::entryProblems($entry, $hasYear) as $problem) {
                $problems[] = "{$photo}: {$problem}";
            }
        }

        foreach ($files as $file) {
            if (! array_key_exists($file, $forms) && in_array(self::extension($file), [...self::PHOTO_TYPES, ...self::OTHER_IMAGE_TYPES], true)) {
                $problems[] = "{$file}: a photo in the folder with no entry in answers.json.";
            }
        }

        return $problems;
    }

    /**
     * Gemini's own count of the tokens each request took, summed and averaged:
     * what a paid key would be billed for. Thinking is billed as output.
     *
     * @param  list<array{model?: string, prompt_tokens?: int, thinking_tokens?: int, output_tokens?: int, total_tokens?: int}>  $requests
     * @return array{requests: int, models: list<string>, mean: array<string, float>, sum: array<string, int>}|null
     */
    public static function usage(array $requests): ?array
    {
        if ($requests === []) {
            return null;
        }

        $sum = ['prompt_tokens' => 0, 'thinking_tokens' => 0, 'output_tokens' => 0, 'total_tokens' => 0];

        foreach ($requests as $request) {
            foreach ($sum as $measure => $_) {
                $sum[$measure] += (int) ($request[$measure] ?? 0);
            }
        }

        return [
            'requests' => count($requests),
            'models' => array_values(array_unique(array_filter(array_map(fn (array $request): string => (string) ($request['model'] ?? ''), $requests)))),
            'mean' => array_map(fn (int $total): float => round($total / count($requests), 1), $sum),
            'sum' => $sum,
        ];
    }

    /**
     * What is wrong with one sheet's entry.
     *
     * @return list<string>
     */
    private static function entryProblems(mixed $entry, bool $hasYear): array
    {
        if (! is_array($entry) || ($entry !== [] && array_is_list($entry))) {
            return ['the entry must be an object of fields.'];
        }

        $problems = [];

        foreach (array_diff(array_keys($entry), self::ENTRY_FIELDS) as $field) {
            $problems[] = "unknown field \"{$field}\" (expected ".implode(', ', self::ENTRY_FIELDS).').';
        }

        $defect = $entry['defect'] ?? null;
        $answer = $entry['answer'] ?? null;

        if ($defect !== null && ! in_array($defect, self::DEFECTS, true)) {
            $problems[] = '"defect" must be one of '.implode(', ', self::DEFECTS).'.';
        }

        if ($answer !== null && ! in_array($answer, self::ANSWERS, true)) {
            $problems[] = '"answer" must be one of '.implode(', ', self::ANSWERS).'.';
        }

        if ($answer === null && ! in_array($defect, self::UNREAD_DEFECTS, true)) {
            $problems[] = 'no "answer" (only a wrong_learner, sideways or unreadable sheet goes without one).';
        }

        $problems = [
            ...$problems,
            ...self::boxProblems($entry, 'consent_boxes', array_keys(ConsentFormScanner::CONSENT_BOXES)),
            ...self::boxProblems($entry, 'allergy_boxes', array_keys(ConsentFormScanner::ALLERGY_BOXES)),
        ];

        $consentBoxes = is_array($entry['consent_boxes'] ?? null) ? $entry['consent_boxes'] : null;

        if ($answer === ConsentFormScanner::ANSWER_MULTIPLE_MARKED) {
            $ticked = $consentBoxes === null ? 0 : count(array_filter($consentBoxes, fn (mixed $tick): bool => in_array($tick, ['yes', true], true)));

            if ($ticked < 2) {
                $problems[] = 'a multiple_marked answer needs "consent_boxes" with at least two boxes "yes".';
            }
        } elseif ($consentBoxes !== null && isset(self::BOXES_FOR_ANSWER[$answer ?? ''])) {
            foreach ($consentBoxes as $box => $tick) {
                $expected = self::BOXES_FOR_ANSWER[$answer][$box] ?? null;

                if ($expected !== null && in_array($tick, self::BOX_VALUES, true) && self::tick($tick) !== $expected) {
                    $problems[] = "\"consent_boxes\" disagree with the answer \"{$answer}\".";

                    break;
                }
            }
        }

        if (array_key_exists('written', $entry)) {
            $written = $entry['written'];

            if (! is_array($written) || ($written !== [] && array_is_list($written))) {
                $problems[] = '"written" must name each line.';
            } else {
                foreach ($written as $line => $text) {
                    if (! array_key_exists($line, ConsentFormScanner::WRITTEN_FIELDS)) {
                        $problems[] = "\"written\" has an unknown line \"{$line}\" (expected ".implode(', ', array_keys(ConsentFormScanner::WRITTEN_FIELDS)).').';
                    } elseif (! is_string($text)) {
                        $problems[] = "\"written\".{$line} must be the words as written, \"\" when blank.";
                    }
                }
            }
        }

        if (array_key_exists('signature_present', $entry) && ! is_bool($entry['signature_present'])) {
            $problems[] = '"signature_present" must be true or false.';
        }

        if (array_key_exists('learner', $entry)) {
            $learner = $entry['learner'];
            $named = fn (string $part): bool => is_array($learner) && is_string($learner[$part] ?? null) && trim($learner[$part]) !== '';

            if (! $named('first_name') || ! $named('last_name')) {
                $problems[] = '"learner" needs a first_name and a last_name.';
            }
        } elseif ($defect === 'wrong_learner') {
            $problems[] = 'a wrong_learner sheet needs the "learner" it is being filed for, or it can never be caught.';
        }

        if ($defect === 'other_year' && ! $hasYear) {
            $problems[] = 'an other_year sheet needs "school_year" in answers.json, or it can never be caught.';
        }

        return $problems;
    }

    /**
     * What is wrong with one group of boxes in an entry.
     *
     * @param  array<mixed>  $entry
     * @param  list<string>  $boxes  the boxes the group has on the sheet
     * @return list<string>
     */
    private static function boxProblems(array $entry, string $field, array $boxes): array
    {
        if (! array_key_exists($field, $entry)) {
            return [];
        }

        $given = $entry[$field];

        if (! is_array($given) || ($given !== [] && array_is_list($given))) {
            return ["\"{$field}\" must name each box."];
        }

        $problems = [];

        foreach ($given as $box => $tick) {
            if (! in_array((string) $box, $boxes, true)) {
                $problems[] = "\"{$field}\" has an unknown box \"{$box}\" (expected ".implode(', ', $boxes).').';
            } elseif (! in_array($tick, self::BOX_VALUES, true)) {
                $problems[] = "\"{$field}\".{$box} must be \"yes\" or \"no\".";
            }
        }

        return $problems;
    }

    private static function extension(string $file): string
    {
        return strtolower(pathinfo($file, PATHINFO_EXTENSION));
    }

    /**
     * Two handwritten lines agree when they say the same words: case, spacing
     * and punctuation aside, and any two ways of writing "nothing" ("wala",
     * "N/A", "-", a blank) are the same answer.
     */
    public static function textsAgree(string $expected, string $read): bool
    {
        $saysExpected = ConsentFormScanner::saysSomething($expected);
        $saysRead = ConsentFormScanner::saysSomething($read);

        if (! $saysExpected || ! $saysRead) {
            return $saysExpected === $saysRead;
        }

        $normal = fn (string $text): string => trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($text))));

        return $normal($expected) === $normal($read);
    }

    /** @return array{kind: string, key: string, expected: mixed, read: mixed, outcome: string, flagged: bool, confident_error: bool} */
    private static function item(string $kind, string $key, mixed $expected, mixed $read, bool $flagged, ?bool $agrees = null): array
    {
        $outcome = match (true) {
            $read === null => self::ABSTAINED,
            ($agrees ?? $read === $expected) => self::CORRECT,
            default => self::WRONG,
        };

        return [
            'kind' => $kind,
            'key' => $key,
            'expected' => $expected,
            'read' => $read,
            'outcome' => $outcome,
            'flagged' => $flagged,
            'confident_error' => $outcome === self::WRONG && ! $flagged,
        ];
    }

    /** A box in the key: yes / no, or true / false. */
    private static function tick(mixed $value): string
    {
        return in_array($value, [true, 'yes', 'ticked', 1, '1'], true) ? ConsentFormScanner::TICKED : ConsentFormScanner::NOT_TICKED;
    }

    /** A box as read: yes / no, or null when the reader could not say. */
    private static function read(mixed $value): ?string
    {
        return in_array($value, [ConsentFormScanner::TICKED, ConsentFormScanner::NOT_TICKED], true) ? $value : null;
    }
}
