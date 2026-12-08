<?php

namespace Tests\Feature;

use App\Support\FunctionalCases;
use App\Support\UsabilityScore;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** The task-based usability test is scored as docs/usability-test.md says. */
class UsabilityScoreTest extends TestCase
{
    private const SHEET = <<<'CSV'
participant,role,case,attempt,outcome,seconds,errors,first_click
P01,school_nurse,SN-09,1,completed,40,0,yes
P01,school_nurse,SN-11,1,assisted,120,2,no
P02,school_nurse,SN-09,1,completed,20,1,yes
P02,school_nurse,SN-11,1,completed,80,0,yes
P01,school_nurse,SN-09,2,completed,20,0,yes
P02,school_nurse,SN-09,2,completed,15,0,yes
P03,feeding_coor,FC-04,1,failed,300,3,no
CSV;

    #[Test]
    public function each_measure_is_counted_from_the_sheet(): void
    {
        $score = UsabilityScore::fromCsv(self::SHEET);

        $this->assertSame(7, $score['attempts']);
        $this->assertSame(3, $score['participants']);
        $this->assertSame(round(5 / 7, 4), $score['completion_rate']);    // 5 of 7 attempts unaided
        $this->assertSame(0.6, $score['first_click_success']);           // 3 of 5 first attempts
        $this->assertSame(0.625, $score['learning_curve']);             // (20/40 + 15/20) / 2
        $this->assertSame(0.75, $score['roles']['school_nurse']['fap']); // 3 of 4 tasks unaided
        $this->assertSame(0.0, $score['roles']['feeding_coor']['fap']);
        $this->assertSame(30.0, $score['cases']['SN-09']['mean_seconds']);
    }

    #[Test]
    public function a_sheet_missing_a_column_or_with_a_bad_line_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        UsabilityScore::fromCsv("participant,role,case\nP01,school_nurse,SN-09");
    }

    #[Test]
    public function every_task_in_the_protocol_is_a_documented_case(): void
    {
        preg_match_all('/\b([A-Z]{2}-\d{2}): "/', (string) file_get_contents(base_path('docs/usability-test.md')), $tasks);
        $this->assertNotEmpty($tasks[1]);
        $this->assertSame([], array_values(array_diff($tasks[1], array_keys(FunctionalCases::documented()))));

        $example = UsabilityScore::fromCsv((string) file_get_contents(base_path('docs/usability/results.example.csv')));
        $this->assertSame(5, $example['attempts']);
    }
}
