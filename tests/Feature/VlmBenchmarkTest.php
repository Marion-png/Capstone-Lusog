<?php

namespace Tests\Feature;

use App\Support\ConsentFormScanner;
use App\Support\VlmBenchmark;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The labelled test of the consent photo reader (docs/iso25010-evaluation.md
 * §5): VlmBenchmark scores a reading against a key written in advance, and
 * `quality:vlm-benchmark` reads a folder of sheets without ever reading one
 * twice. The reader is stubbed: no test spends the Gemini allowance.
 */
class VlmBenchmarkTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = storage_path('framework/testing/vlm-'.uniqid());
        File::makeDirectory($this->folder, 0775, true);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->folder);
        parent::tearDown();
    }

    /** A reading of a partial consent with a food allergy, as interpret() shapes it. */
    private static function draft(array $overrides = []): array
    {
        return array_replace_recursive([
            'answer' => 'partial',
            'consent_boxes' => ['all' => 'no', 'specific' => 'yes', 'deny' => 'no'],
            'allergy_boxes' => ['allergy' => 'yes', 'allergy_food' => 'yes', 'allergy_medicine' => 'no'],
            'consent_reason' => '',
            'written' => [
                'consent_exceptions' => ['text' => 'Bakuna', 'confident' => true, 'readable' => true],
                'allergy_food' => ['text' => 'Hipon', 'confident' => true, 'readable' => true],
                'allergy_medicine' => ['text' => 'wala', 'confident' => true, 'readable' => true],
            ],
            'field_notes' => [],
            'unclear_fields' => [],
            'signature_present' => true,
            'student_name' => 'Mira Dela Paz',
            'form_date' => ['text' => '', 'year' => 0, 'month' => 0, 'day' => 0],
            'unreadable' => false,
            'learner_mismatch' => false,
            'turn' => 0,
        ], $overrides);
    }

    private static function key(array $overrides = []): array
    {
        return array_replace_recursive([
            'answer' => 'partial',
            'allergy_boxes' => ['allergy' => 'yes', 'allergy_food' => 'yes', 'allergy_medicine' => 'no'],
            'written' => ['consent_exceptions' => 'bakuna', 'allergy_food' => 'Hipon', 'allergy_medicine' => ''],
            'signature_present' => true,
        ], $overrides);
    }

    #[Test]
    public function a_sheet_read_right_is_correct_on_every_value(): void
    {
        $scored = VlmBenchmark::score(self::draft(), self::key());

        $this->assertNull($scored['defect']);
        // Answer, 3 consent boxes, 3 allergy boxes, 3 lines, the signature.
        $this->assertCount(11, $scored['items']);
        $this->assertSame([VlmBenchmark::CORRECT], array_values(array_unique(array_column($scored['items'], 'outcome'))));
    }

    #[Test]
    public function case_punctuation_and_ways_of_writing_nothing_are_not_differences(): void
    {
        $this->assertTrue(VlmBenchmark::textsAgree('Hipon, Itlog', 'hipon itlog.'));
        $this->assertTrue(VlmBenchmark::textsAgree('', 'wala'));
        $this->assertTrue(VlmBenchmark::textsAgree('N/A', '-'));
        $this->assertFalse(VlmBenchmark::textsAgree('', 'Hipon'));
        $this->assertFalse(VlmBenchmark::textsAgree('Hipon', 'Isda'));
    }

    #[Test]
    public function a_wrong_value_the_reader_did_not_flag_is_a_confident_error_and_a_flagged_one_is_not(): void
    {
        $scored = VlmBenchmark::score(self::draft([
            // Missed the medicine allergy and said so nowhere: the dangerous case.
            'allergy_boxes' => ['allergy_medicine' => 'no'],
            'written' => ['allergy_medicine' => ['text' => '']],
            // Misread the food line, but marked it for the adviser to check.
            'unclear_fields' => ['allergy_food'],
        ]), self::key([
            'allergy_boxes' => ['allergy_medicine' => 'yes'],
            'written' => ['allergy_medicine' => 'Amoxicillin', 'allergy_food' => 'Hipon ug Itlog'],
        ]));

        $byKey = collect($scored['items'])->keyBy(fn ($item) => $item['kind'].':'.$item['key']);

        $this->assertTrue($byKey['allergy_box:allergy_medicine']['confident_error']);
        $this->assertTrue($byKey['text:allergy_medicine']['confident_error']);
        $this->assertSame(VlmBenchmark::WRONG, $byKey['text:allergy_food']['outcome']);
        $this->assertFalse($byKey['text:allergy_food']['confident_error']);

        $summary = VlmBenchmark::summarise([$scored]);
        $this->assertSame(2, $summary['critical_confident_errors']);
        $this->assertSame(100.0, $summary['answer_accuracy']);
    }

    #[Test]
    public function what_the_reader_could_not_make_out_is_an_abstention_not_an_error(): void
    {
        $scored = VlmBenchmark::score(self::draft([
            'answer' => 'unclear',
            'consent_boxes' => ['specific' => 'unclear'],
            'consent_reason' => 'A box could not be made out.',
            'written' => ['allergy_food' => ['text' => ConsentFormScanner::UNREADABLE_TEXT, 'readable' => false]],
        ]), self::key());

        $abstained = collect($scored['items'])->where('outcome', VlmBenchmark::ABSTAINED)->pluck('key')->all();
        $this->assertSame(['answer', 'specific', 'allergy_food'], $abstained);

        $summary = VlmBenchmark::summarise([$scored]);
        $this->assertSame(0, $summary['kinds']['answer']['confident_errors']);
        $this->assertNull($summary['answer_accuracy']);
    }

    #[Test]
    public function a_planted_defect_is_scored_on_whether_it_was_caught(): void
    {
        $sideways = VlmBenchmark::score(self::draft(['turn' => 90]), self::key(['defect' => 'sideways']));
        $missed = VlmBenchmark::score(self::draft(), self::key(['defect' => 'unreadable']));

        $this->assertSame([true, []], [$sideways['defect_caught'], $sideways['items']]);
        $this->assertFalse($missed['defect_caught']);
        $this->assertSame(['planted' => 2, 'caught' => 1, 'rate' => 50.0], VlmBenchmark::summarise([$sideways, $missed])['defects']);
    }

    #[Test]
    public function the_command_reads_each_sheet_once_and_carries_on_the_next_run(): void
    {
        foreach (['form-01.png', 'form-02.png', 'form-03.png'] as $photo) {
            File::put($this->folder.'/'.$photo, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aS6sAAAAASUVORK5CYII='));
        }

        File::put($this->folder.'/answers.json', json_encode(['forms' => [
            'form-01.png' => self::key(['learner' => ['first_name' => 'Mira', 'last_name' => 'Dela Paz']]),
            // The sheet reads "Mira Dela Paz"; filed for another child, it must be caught.
            'form-02.png' => self::key(['defect' => 'wrong_learner', 'learner' => ['first_name' => 'Jose', 'last_name' => 'Santos']]),
            'form-03.png' => self::key(['allergy_boxes' => ['allergy_medicine' => 'yes']]),
        ]]));

        $reader = new class(self::draft()) extends ConsentFormScanner
        {
            public array $read = [];

            public function __construct(private array $draft) {}

            public function isAvailable(): bool
            {
                return true;
            }

            public function scan(UploadedFile $photo, array $closeups = []): array
            {
                $this->read[] = $photo->getClientOriginalName();

                return $this->draft;
            }
        };
        $this->app->instance(ConsentFormScanner::class, $reader);

        $this->artisan('quality:vlm-benchmark', ['folder' => $this->folder, '--limit' => 2])
            ->expectsOutputToContain('1 still to read')
            ->assertSuccessful();
        $this->assertSame(['form-01.png', 'form-02.png'], $reader->read);

        $json = $this->folder.'/result.json';
        $this->artisan('quality:vlm-benchmark', ['folder' => $this->folder, '--json' => $json])
            ->expectsOutputToContain('What the reader got wrong')
            ->assertSuccessful();
        // Only the sheet not read before was sent to the reader.
        $this->assertSame(['form-01.png', 'form-02.png', 'form-03.png'], $reader->read);

        $result = json_decode((string) File::get($json), true);
        $this->assertSame(0, $result['pending']);
        $this->assertEquals(['planted' => 1, 'caught' => 1, 'rate' => 100], $result['defects']);
        // form-03's missed medicine allergy, read with no flag on it.
        $this->assertSame(1, $result['critical_confident_errors']);

        $this->artisan('quality:vlm-benchmark', ['folder' => $this->folder, '--score-only' => true])->assertSuccessful();
        $this->assertCount(3, $reader->read);
    }
}
