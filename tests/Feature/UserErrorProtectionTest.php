<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\Consultation;
use App\Models\Event;
use App\Models\HealthConsentForm;
use App\Models\Institution;
use App\Models\Medicine;
use App\Models\StudentHealthRecord;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * ISO/IEC 25023 UEp-1-G, avoidance of user operation error: what share of the
 * inputs a user can operate are protected from causing a malfunction?
 *
 * B is every input a role can reach: each role opens every page it is allowed
 * to, and every form on those pages (filters included) is read — each text,
 * number, date, select, radio, checkbox, textarea and file a user can fill.
 * Each input is then sent, one at a time and with the rest of the form as the
 * page left it, the mistakes a user (or a mistyping hand) can make: nothing,
 * a list where one value belongs, ten thousand characters, markup and quote
 * marks, and a value of the wrong kind (a word for a number, the 30th of
 * February, an option that is not offered, a script for a photo). A is the
 * inputs for which every one of those mistakes was answered without a
 * malfunction — refused, corrected or stored, but never a server error.
 *
 * The target is that every input is protected. Set QUALITY_REPORT to a file
 * path to write the counts there (docs/iso25010-evaluation.md).
 *
 * It crawls every page of every role, so it runs apart from the default suite:
 * `php artisan test --group=quality` (phpunit.xml leaves the group out).
 */
#[Group('quality')]
class UserErrorProtectionTest extends TestCase
{
    use RefreshDatabase;

    private const LRN = '900000000301';

    private Institution $school;

    /** @var array<string, string> */
    private array $params = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        // A malformed input must not reach a provider as anything but data;
        // every outside service answers emptily.
        Http::fake(['*' => Http::response([], 200)]);

        $this->school = Institution::create(['name' => 'Error Protection National High School', 'status' => 'active']);
        $record = $this->learner(self::LRN, 'Villanueva, Corazon T.', 'Grade 7 / MAAYOS');
        $this->learner('900000000302', 'Dumalagan, Ernesto P.', 'Grade 7 / MAAYOS');

        $consultation = Consultation::create([
            'institution_id' => $this->school->id,
            'consulted_at' => now(),
            'student_name' => 'Villanueva, Corazon T.',
            'grade_section' => 'Grade 7 - MAAYOS',
            'condition' => 'Headache',
            'status' => 'treated',
        ]);

        $medicine = Medicine::create([
            'institution_id' => $this->school->id,
            'name' => 'Paracetamol',
            'stock_quantity' => 40,
            'minimum_threshold' => 10,
            'unit' => 'tablets',
        ]);

        $announcement = Announcement::create([
            'institution_id' => $this->school->id,
            'title' => 'Deworming day',
            'body' => 'Bring a signed slip.',
            'priority' => Announcement::PRIORITY_NORMAL,
            'audience' => 'all',
            'posted_by_name' => 'Test Nurse',
            'posted_by_role' => 'school_nurse',
        ]);

        $event = Event::create([
            'institution_id' => $this->school->id,
            'title' => 'Vision screening',
            'event_date' => now()->addWeek()->toDateString(),
            'category' => 'health',
            'created_by_name' => 'Test Nurse',
            'created_by_role' => 'school_nurse',
        ]);

        $form = HealthConsentForm::create([
            'institution_id' => $this->school->id,
            'token' => Str::random(40),
            'student_lrn' => self::LRN,
            'school_year' => HealthConsentForm::currentSchoolYear(),
            'student_name' => 'Villanueva, Corazon T.',
            'grade_level' => 'Grade 7',
            'section' => 'MAAYOS',
            'division' => HealthConsentForm::DEFAULT_DIVISION,
            'school_name' => $this->school->name,
            'school_address' => HealthConsentForm::DEFAULT_SCHOOL_ADDRESS,
            'status' => HealthConsentForm::STATUS_DRAFT,
            'services' => [],
        ]);

        $this->params = [
            '{lrn}' => self::LRN,
            '{record}' => (string) $record->id,
            '{index}' => '0',
            '{consultation}' => (string) $consultation->id,
            '{medicine}' => (string) $medicine->id,
            '{announcement}' => (string) $announcement->id,
            '{event}' => (string) $event->id,
            '{form}' => (string) $form->id,
            '{institution}' => (string) $this->school->id,
        ];
    }

    /** @return array<string, array{0: string}> */
    public static function roles(): array
    {
        $roles = [];

        foreach (['school_nurse', 'clinic_staff', 'clinic_teacher', 'class_adviser', 'school_head', 'feeding_coor', 'school_admin', 'system_admin'] as $role) {
            $roles[$role] = [$role];
        }

        return $roles;
    }

    #[Test]
    #[DataProvider('roles')]
    public function every_input_a_role_can_operate_survives_every_mistake(string $role): void
    {
        $forms = $this->formsFor($role);
        $inputs = 0;
        $protected = 0;
        $failures = [];

        foreach ($forms as $form) {
            foreach ($form['fields'] as $name => $field) {
                if (! $field['operable']) {
                    continue;
                }

                $inputs++;
                $broke = [];

                foreach ($this->mistakesFor($field) as $label => $mistake) {
                    $status = $this->submit($role, $form, $name, $mistake);

                    if ($status >= 500) {
                        $broke[] = "{$label} → HTTP {$status}";
                    }
                }

                if ($broke === []) {
                    $protected++;
                } else {
                    $failures[] = "{$form['method']} {$form['action']} [{$name}]: ".implode(', ', $broke);
                }
            }
        }

        $this->report($role, count($forms), $inputs, $protected, $failures);

        $this->assertGreaterThan(0, $inputs, "{$role} was offered no input at all.");
        $this->assertSame([], $failures, implode("\n", $failures));
    }

    /**
     * Every distinct form on every page the role may open, with the values
     * the page fills it with.
     *
     * @return list<array{method: string, action: string, page: string, fields: array<string, array{type: string, operable: bool, values: list<string>, options: list<string>}>}>
     */
    private function formsFor(string $role): array
    {
        $forms = [];

        foreach ($this->pages() as $page) {
            $response = $this->flushSession()->withSession($this->sessionFor($role))->get($page);

            if ($response->getStatusCode() !== 200 || ! str_contains((string) $response->headers->get('Content-Type'), 'html')) {
                continue;
            }

            foreach ($this->parseForms((string) $response->getContent(), $page) as $form) {
                $key = $form['method'].' '.$form['action'].' '.implode(',', array_keys($form['fields']));
                $forms[$key] ??= $form;
            }
        }

        $this->flushSession();

        return array_values($forms);
    }

    /** @return list<string> every GET route, its parameters filled from this school's rows */
    private function pages(): array
    {
        $skip = ['storage/{path}', 'up', 'logout'];
        $pages = [];

        foreach (Route::getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true) || in_array($route->uri(), $skip, true)) {
                continue;
            }

            $uri = strtr($route->uri(), $this->params);

            if (! str_contains($uri, '{')) {
                $pages[] = '/'.ltrim($uri, '/');
            }
        }

        return array_values(array_unique($pages));
    }

    /** @return list<array{method: string, action: string, page: string, fields: array<string, array{type: string, operable: bool, values: list<string>, options: list<string>}>}> */
    private function parseForms(string $html, string $page): array
    {
        $dom = new DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        libxml_clear_errors();
        $xpath = new DOMXPath($dom);
        $forms = [];

        foreach ($xpath->query('//form') as $element) {
            /** @var DOMElement $element */
            $method = strtoupper($element->getAttribute('method') ?: 'GET');
            $action = trim($element->getAttribute('action'));
            $path = $action === '' ? parse_url($page, PHP_URL_PATH) : parse_url($action, PHP_URL_PATH);
            $host = $action === '' ? null : parse_url($action, PHP_URL_HOST);

            // A dialog's own form closes the dialog and sends nothing; and only
            // this application's pages are submitted, never another site.
            if (! in_array($method, ['GET', 'POST'], true)
                || ! is_string($path) || ! str_starts_with($path, '/')
                || ($host !== null && $host !== 'localhost')) {
                continue;
            }

            $fields = [];

            foreach ($xpath->query('.//input|.//select|.//textarea', $element) as $control) {
                /** @var DOMElement $control */
                $name = $control->getAttribute('name');

                if ($name === '' || $control->hasAttribute('disabled')) {
                    continue;
                }

                $tag = strtolower($control->tagName);
                $type = $tag === 'input' ? strtolower($control->getAttribute('type') ?: 'text') : $tag;

                if (in_array($type, ['submit', 'button', 'reset', 'image'], true)) {
                    continue;
                }

                $fields[$name] ??= [
                    'type' => $type,
                    'operable' => ! in_array($type, ['hidden'], true) && ! $control->hasAttribute('readonly'),
                    'values' => [],
                    'options' => [],
                ];

                if ($tag === 'select') {
                    foreach ($xpath->query('.//option', $control) as $option) {
                        /** @var DOMElement $option */
                        $value = $option->hasAttribute('value') ? $option->getAttribute('value') : trim($option->textContent);
                        $fields[$name]['options'][] = $value;

                        if ($option->hasAttribute('selected')) {
                            $fields[$name]['values'] = [$value];
                        }
                    }

                    $fields[$name]['values'] = $fields[$name]['values'] ?: array_slice(array_values(array_filter($fields[$name]['options'], fn ($v) => $v !== '')), 0, 1);
                } elseif ($tag === 'textarea') {
                    $fields[$name]['values'] = [trim($control->textContent)];
                } elseif (in_array($type, ['checkbox', 'radio'], true)) {
                    $fields[$name]['options'][] = $control->getAttribute('value') ?: 'on';

                    if ($control->hasAttribute('checked')) {
                        $fields[$name]['values'][] = $control->getAttribute('value') ?: 'on';
                    }
                } elseif ($type !== 'file') {
                    $fields[$name]['values'][] = $control->getAttribute('value');
                }
            }

            $forms[] = ['method' => $method, 'action' => $path, 'page' => $page, 'fields' => $fields];
        }

        return $forms;
    }

    /**
     * The mistakes one input is sent.
     *
     * @param  array{type: string, operable: bool, values: list<string>, options: list<string>}  $field
     * @return array<string, mixed>
     */
    private function mistakesFor(array $field): array
    {
        if ($field['type'] === 'file') {
            return [
                'no file' => null,
                'a script for a file' => UploadedFile::fake()->createWithContent('photo.php', '<?php echo "x";'),
                'an empty file' => UploadedFile::fake()->create('empty.jpg', 0, 'image/jpeg'),
                'text where a file goes' => 'not-a-file',
            ];
        }

        $wrongKind = match ($field['type']) {
            'number', 'range' => 'twelve',
            'date', 'datetime-local', 'month', 'week', 'time' => '2026-02-30',
            'email' => 'not-an-email',
            'select', 'radio', 'checkbox' => 'not-an-offered-option',
            default => "\u{0000}\u{FFFF}",
        };

        return [
            'nothing' => '',
            'a list instead of a value' => ['first', ['nested']],
            '10,000 characters' => str_repeat('A', 10000),
            'markup and quotes' => "<script>alert('x')</script>\"' OR '1'='1",
            'a value of the wrong kind' => $wrongKind,
            'a huge number' => '-99999999999999999999999999',
        ];
    }

    /**
     * @param  array{method: string, action: string, page: string, fields: array<string, array{type: string, operable: bool, values: list<string>, options: list<string>}>}  $form
     */
    private function submit(string $role, array $form, string $target, mixed $mistake): int
    {
        $pairs = [];
        $files = [];

        foreach ($form['fields'] as $name => $field) {
            if ($name === $target) {
                continue;
            }

            if ($field['type'] === 'file') {
                continue;
            }

            foreach ($field['values'] as $value) {
                $pairs[] = rawurlencode($name).'='.rawurlencode((string) $value);
            }
        }

        parse_str(implode('&', $pairs), $data);
        $key = preg_replace('/\[\]$/', '', $target);

        if ($mistake instanceof UploadedFile) {
            data_set($files, $this->dotted($key), $mistake);
        } elseif ($mistake !== null) {
            data_set($data, $this->dotted($key), $mistake);
        }

        // Each mistake starts from the same school and the same session: a
        // mistake that was stored must not change what the next one meets.
        DB::beginTransaction();

        try {
            $this->flushSession()->withSession($this->sessionFor($role));
            $response = $this->call($form['method'] === 'GET' ? 'GET' : 'POST', $form['action'], $data, [], $files, ['HTTP_ACCEPT' => 'text/html']);

            return $response->getStatusCode();
        } finally {
            DB::rollBack();
        }
    }

    private function dotted(string $name): string
    {
        // "marks[123][status]" → "marks.123.status"
        return str_replace(['][', '[', ']'], ['.', '.', ''], $name);
    }

    /** @param list<string> $failures */
    private function report(string $role, int $forms, int $inputs, int $protected, array $failures): void
    {
        $path = getenv('QUALITY_REPORT');

        if (! is_string($path) || $path === '') {
            return;
        }

        $report = is_file($path) ? (json_decode((string) file_get_contents($path), true) ?: []) : [];
        $report[$role] = compact('forms', 'inputs', 'protected', 'failures');
        file_put_contents($path, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL);
    }

    /** @return array<string, mixed> */
    private function sessionFor(string $role): array
    {
        $session = [
            'active_role' => $role,
            'active_name' => 'Test '.$role,
            'active_username' => 'test.'.$role,
        ];

        if ($role !== 'system_admin') {
            $session['active_institution_id'] = $this->school->id;
            $session['active_school_name'] = $this->school->name;
        }

        if ($role === 'class_adviser') {
            $session['assigned_grade_level'] = 'Grade 7';
            $session['assigned_section'] = 'MAAYOS';
            $session['assigned_school_name'] = $this->school->name;
        }

        return $session;
    }

    private function learner(string $lrn, string $name, string $section): StudentHealthRecord
    {
        [$last, $rest] = explode(', ', $name, 2);

        return StudentHealthRecord::create([
            'institution_id' => $this->school->id,
            'school_year' => StudentHealthRecord::currentSchoolYear(),
            'school_name' => $this->school->name,
            'student_name' => $name,
            'student_id' => $lrn,
            'section' => $section,
            'baseline_nutritional_status' => 'Wasted',
            'baseline_weight_kg' => '30',
            'baseline_height_cm' => '150',
            'baseline_bmi_value' => '13.3',
            'baseline_recorded_at' => now()->subWeeks(2)->toDateString(),
            'student_details' => [
                'last_name' => $last,
                'first_name' => $rest,
                'grade_level' => 'Grade 7',
                'section' => 'MAAYOS',
                'gender' => 'Female',
                'birth_date' => '2013-03-04',
            ],
        ]);
    }
}
