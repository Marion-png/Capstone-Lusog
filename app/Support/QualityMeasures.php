<?php

namespace App\Support;

use App\Casts\EncryptedArray;
use App\Casts\EncryptedBoolean;
use App\Casts\EncryptedString;
use App\Models\AuditLog;
use App\Models\ParentalConsentForm;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * The ISO/IEC 25010 quality measures the system can compute from its own
 * records, for docs/iso25010-evaluation.md. Each one is a count with a ratio
 * over it, never a rating, so the evaluation of these characteristics rests on
 * what the system did rather than on what its users felt.
 *
 * Read-only: it selects and decrypts, and writes nothing. A model read writes
 * no audit entry (Auditable listens to created / updated / deleted only), so a
 * run against the shared database leaves no trace in it. It reports totals
 * only — no learner, parent or account is named in what it returns.
 *
 * One measure per method, each with the ISO/IEC 25023 measure it answers:
 *
 *  - vlmCorrectness()       FCr-1-G functional correctness, of the consent photo reader
 *  - encryption()           SCo-2-G data encryption correctness
 *  - auditTrail()           SIn-1-G data integrity, SAc-1-G user audit trail completeness, SAc-2-S system log retention
 *  - credentials()          SAu-2-S authentication rules conformity (how passwords are stored)
 */
final class QualityMeasures
{
    /** The casts that encrypt a column at rest (CLAUDE.md, Encryption at rest). */
    private const ENCRYPTED_CASTS = [EncryptedString::class, EncryptedArray::class, EncryptedBoolean::class];

    /** Rows per round trip when walking a whole table. */
    private const CHUNK = 1000;

    /**
     * How often the consent photo reader's proposal was what the adviser filed.
     *
     * Every upload read from a photo keeps, per service and per field, what the
     * reader pre-filled beside what was saved (ConsentReviewLog). A proposal
     * the adviser kept is counted correct, one they changed is counted wrong.
     * Three kinds of entry are left out, because they say nothing about the
     * reader's accuracy: a value it did not propose (null — it could not read
     * the sheet), a row it left as "check the paper" (the reader declining to
     * decide is an abstention, counted apart), and a service the system
     * rules out for the learner before the reader is asked (Not offered on both
     * sides: the school's list, or Iron for a male learner).
     *
     * The adviser's saved value is taken as the truth. That holds only as far
     * as advisers check the paper, so the evaluation plan pairs this with a
     * labelled test set (docs/iso25010-evaluation.md, FCr-1-G).
     *
     * @return array{forms: int, forms_without_edit: int, answer: array{proposed: int, correct: int}, services: array{proposed: int, correct: int, abstained: int}, fields: array{proposed: int, correct: int}, overall: array{proposed: int, correct: int}}
     */
    public static function vlmCorrectness(): array
    {
        $result = [
            'forms' => 0,
            'forms_without_edit' => 0,
            'answer' => ['proposed' => 0, 'correct' => 0],
            'services' => ['proposed' => 0, 'correct' => 0, 'abstained' => 0],
            'fields' => ['proposed' => 0, 'correct' => 0],
            'overall' => ['proposed' => 0, 'correct' => 0],
        ];

        if (! SchemaCache::hasColumn('parental_consent_forms', 'scan_review')) {
            return $result;
        }

        // The review log is encrypted, so which rows carry one is decided
        // here, after reading, never in SQL.
        ParentalConsentForm::query()
            ->select(['id', 'scan_review'])
            ->chunkById(self::CHUNK, function ($forms) use (&$result): void {
                foreach ($forms as $form) {
                    $review = $form->scan_review;

                    if (! is_array($review) || ! isset($review['services'], $review['fields'])) {
                        continue;
                    }

                    $result['forms']++;
                    $wrong = 0;

                    foreach ((array) $review['services'] as $entry) {
                        $vlm = $entry['vlm'] ?? null;
                        $final = $entry['final'] ?? null;

                        if ($vlm === null) {
                            continue;
                        }

                        if ($vlm === ConsentReviewLog::CHECK) {
                            $result['services']['abstained']++;

                            continue;
                        }

                        if ($vlm === ConsentReviewLog::NOT_OFFERED && $final === ConsentReviewLog::NOT_OFFERED) {
                            continue;
                        }

                        $result['services']['proposed']++;

                        if ($vlm === $final) {
                            $result['services']['correct']++;
                        } else {
                            $wrong++;
                        }
                    }

                    foreach ((array) $review['fields'] as $field => $entry) {
                        if (($entry['vlm'] ?? null) === null) {
                            continue;
                        }

                        $correct = ! ($entry['edited'] ?? false);
                        $bucket = $field === 'consent_type' ? 'answer' : 'fields';

                        $result[$bucket]['proposed']++;
                        $result[$bucket]['correct'] += $correct ? 1 : 0;
                        $wrong += $correct ? 0 : 1;
                    }

                    if ($wrong === 0) {
                        $result['forms_without_edit']++;
                    }
                }
            });

        foreach (['answer', 'services', 'fields'] as $bucket) {
            $result['overall']['proposed'] += $result[$bucket]['proposed'];
            $result['overall']['correct'] += $result[$bucket]['correct'];
        }

        return $result;
    }

    /**
     * Whether every value in an encrypted column is ciphertext this APP_KEY
     * opens.
     *
     * Each stored value is one of three: **encrypted** (decrypts, MAC checked),
     * **plaintext** (written before encryption at rest, or by a path that
     * skipped the cast — personal data readable by anyone with the database),
     * or **unopenable** (ciphertext under another key: the data is lost). An
     * empty string or NULL holds nothing and is not counted.
     *
     * @param  list<class-string<Model>>|null  $models  null for every model in app/Models
     * @return array{columns: list<array{table: string, column: string, encrypted: int, plaintext: int, unopenable: int}>, encrypted: int, plaintext: int, unopenable: int}
     */
    public static function encryption(?array $models = null): array
    {
        $result = ['columns' => [], 'encrypted' => 0, 'plaintext' => 0, 'unopenable' => 0];

        foreach (self::encryptedColumns($models) as $table => [$key, $columns]) {
            $counts = array_fill_keys($columns, ['encrypted' => 0, 'plaintext' => 0, 'unopenable' => 0]);

            DB::table($table)
                ->select([$key, ...$columns])
                ->orderBy($key)
                ->chunkById(self::CHUNK, function ($rows) use (&$counts, $columns): void {
                    foreach ($rows as $row) {
                        foreach ($columns as $column) {
                            $value = $row->{$column};

                            if ($value === null || $value === '') {
                                continue;
                            }

                            $counts[$column][self::classify((string) $value)]++;
                        }
                    }
                }, $key);

            foreach ($counts as $column => $count) {
                $result['columns'][] = ['table' => $table, 'column' => $column, ...$count];

                foreach (['encrypted', 'plaintext', 'unopenable'] as $kind) {
                    $result[$kind] += $count[$kind];
                }
            }
        }

        return $result;
    }

    /**
     * The audit trail, measured three ways.
     *
     *  - **Integrity:** each sealed entry's HMAC recomputed (AuditSeal), so an
     *    entry changed behind the triggers' back is counted, as `audit:verify`
     *    counts it.
     *  - **Attribution:** the share of entries that name who acted (a username
     *    or a role). A failed sign-in by an unknown name is still attributed to
     *    the name typed, so an entry naming nobody is a gap in the trail. A
     *    command on the server names itself (AuditTrail::CONSOLE_ROLE); the
     *    entries written before it did can never be rewritten, so $since also
     *    counts the entries made from that moment on, and the newest entry
     *    naming nobody is given so the reader can see where the gap ends.
     *  - **Retention:** how far back the trail reaches, and how many ids are
     *    missing between the first and the last. Triggers refuse a DELETE, so a
     *    missing id is a write that was rolled back, not an entry removed — the
     *    figure is there so that claim can be checked, not assumed.
     *
     * @return array{entries: int, sealed: int, altered: int, unsealed: int, attributed: int, first_entry: string|null, last_entry: string|null, missing_ids: int, last_unattributed: string|null, since: string|null, since_entries: int, since_attributed: int}
     */
    public static function auditTrail(?CarbonInterface $since = null): array
    {
        $result = [
            'entries' => 0, 'sealed' => 0, 'altered' => 0, 'unsealed' => 0, 'attributed' => 0,
            'first_entry' => null, 'last_entry' => null, 'missing_ids' => 0, 'last_unattributed' => null,
            'since' => $since?->toIso8601String(), 'since_entries' => 0, 'since_attributed' => 0,
        ];

        if (! SchemaCache::hasTable('audit_logs')) {
            return $result;
        }

        $span = DB::table('audit_logs')
            ->selectRaw('count(*) as entries, min(id) as first_id, max(id) as last_id, min(created_at) as first_at, max(created_at) as last_at')
            ->first();

        $result['entries'] = (int) $span->entries;
        $result['first_entry'] = $span->first_at !== null ? (string) $span->first_at : null;
        $result['last_entry'] = $span->last_at !== null ? (string) $span->last_at : null;
        $result['missing_ids'] = $span->entries > 0 ? ((int) $span->last_id - (int) $span->first_id + 1) - (int) $span->entries : 0;

        AuditLog::query()->chunkById(self::CHUNK, function ($logs) use (&$result, $since): void {
            foreach ($logs as $log) {
                $result[AuditSeal::status($log)]++;
                $attributed = filled($log->actor_username) || filled($log->actor_role);
                $at = $log->created_at;

                if ($attributed) {
                    $result['attributed']++;
                } elseif ($at !== null && ($result['last_unattributed'] === null || $at->greaterThan($result['last_unattributed']))) {
                    $result['last_unattributed'] = $at->toIso8601String();
                }

                if ($since !== null && $at !== null && $at->greaterThanOrEqualTo($since)) {
                    $result['since_entries']++;
                    $result['since_attributed'] += $attributed ? 1 : 0;
                }
            }
        });

        return $result;
    }

    /**
     * How the accounts' passwords are stored: by a slow, salted algorithm
     * (bcrypt or Argon2), by anything else, or not at all. An empty hash
     * matches no password (CLAUDE.md, Sign-in hardening), so it locks the
     * account rather than opening it, but it is still counted.
     *
     * @return array{accounts: int, strong: int, other: int, empty: int, algorithms: array<string, int>}
     */
    public static function credentials(): array
    {
        $result = ['accounts' => 0, 'strong' => 0, 'other' => 0, 'empty' => 0, 'algorithms' => []];

        if (! SchemaCache::hasTable('accounts')) {
            return $result;
        }

        DB::table('accounts')->select(['id', 'password_hash'])->orderBy('id')
            ->chunkById(self::CHUNK, function ($accounts) use (&$result): void {
                foreach ($accounts as $account) {
                    $result['accounts']++;
                    $hash = (string) ($account->password_hash ?? '');

                    if ($hash === '') {
                        $result['empty']++;

                        continue;
                    }

                    $algorithm = password_get_info($hash)['algoName'];
                    $result['algorithms'][$algorithm] = ($result['algorithms'][$algorithm] ?? 0) + 1;
                    $result[in_array($algorithm, ['bcrypt', 'argon2i', 'argon2id'], true) ? 'strong' : 'other']++;
                }
            });

        ksort($result['algorithms']);

        return $result;
    }

    /** A count over a total as a percentage, or null when there is nothing to count. */
    public static function percent(int $count, int $total): ?float
    {
        return $total > 0 ? round($count / $total * 100, 2) : null;
    }

    /** encrypted, plaintext or unopenable — one stored value. */
    private static function classify(string $value): string
    {
        try {
            Crypt::decryptString($value);

            return 'encrypted';
        } catch (DecryptException) {
            return DecryptedValues::looksEncrypted($value) ? 'unopenable' : 'plaintext';
        }
    }

    /**
     * Every column a model encrypts through App\Casts, by table, with the
     * table's key. A table or column the database does not have yet (a
     * migration not run) is skipped.
     *
     * @param  list<class-string<Model>>|null  $models
     * @return array<string, array{0: string, 1: list<string>}>
     */
    private static function encryptedColumns(?array $models): array
    {
        $models ??= self::models();
        $tables = [];

        foreach ($models as $class) {
            /** @var Model $model */
            $model = new $class;
            $table = $model->getTable();

            if (! SchemaCache::hasTable($table)) {
                continue;
            }

            foreach ($model->getCasts() as $column => $cast) {
                if (in_array($cast, self::ENCRYPTED_CASTS, true) && SchemaCache::hasColumn($table, $column)) {
                    $tables[$table][0] = $model->getKeyName();
                    $tables[$table][1][] = $column;
                }
            }
        }

        foreach ($tables as $table => [$key, $columns]) {
            $tables[$table] = [$key, array_values(array_unique($columns))];
        }

        ksort($tables);

        return $tables;
    }

    /** @return list<class-string<Model>> */
    private static function models(): array
    {
        $models = [];

        foreach (glob(app_path('Models/*.php')) ?: [] as $file) {
            $class = 'App\\Models\\'.basename($file, '.php');

            if (class_exists($class) && is_subclass_of($class, Model::class) && ! (new \ReflectionClass($class))->isAbstract()) {
                $models[] = $class;
            }
        }

        sort($models);

        return $models;
    }
}
