<?php

namespace Tests\Feature;

use App\Models\Institution;
use App\Models\Medicine;
use App\Models\StudentHealthRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The inputs UserErrorProtectionTest found failing (ISO/IEC 25023 UEp-1-G),
 * kept in the default suite: that crawl runs in the `quality` group only. A
 * list sent where one value belongs is refused or ignored, never a server
 * error.
 */
class MalformedInputTest extends TestCase
{
    use RefreshDatabase;

    private Institution $school;

    protected function setUp(): void
    {
        parent::setUp();

        $this->school = Institution::create(['name' => 'Malformed Input School', 'status' => 'active']);
    }

    /** @return array<string, mixed> */
    private function signedIn(string $role, array $extra = []): array
    {
        return array_merge([
            'active_role' => $role,
            'active_name' => 'Test '.$role,
            'active_username' => 'test.'.$role,
            'active_school_name' => $this->school->name,
            'active_institution_id' => $this->school->id,
        ], $extra);
    }

    private function adviser(): array
    {
        return $this->signedIn('class_adviser', [
            'assigned_grade_level' => 'Grade 7',
            'assigned_section' => 'MAAYOS',
        ]);
    }

    /** @return array<string, mixed> */
    private function card(array $override = []): array
    {
        return array_merge([
            'last_name' => 'Malunggay',
            'first_name' => 'Tisoy',
            'middle_name' => 'Kalamansi',
            'lrn' => '900000000401',
            'birth_month' => 5,
            'birth_day' => 12,
            'birth_year' => 2013,
            'birthplace' => 'Davao City',
            'parent_guardian' => 'Lorna Malunggay',
            'address' => '7 Invented St',
            'telephone_no' => '09170000000',
            'gender' => 'Male',
            'height_cm' => 140,
            'weight_kg' => 32,
            'grade_level' => 'Grade 7',
            'section' => 'MAAYOS',
        ], $override);
    }

    #[Test]
    public function a_list_in_a_page_filter_opens_the_page_unfiltered(): void
    {
        $this->withSession($this->signedIn('school_nurse'))
            ->get('/dashboard/student-health-records?grade[]=Grade%207&gender[0]=Male&search=Mal')
            ->assertOk();
    }

    #[Test]
    public function a_list_for_the_advisers_class_falls_back_to_their_own(): void
    {
        $this->withSession($this->adviser())
            ->post('/adviser/store', $this->card(['grade_level' => ['Grade 9'], 'section' => ['ELSEWHERE']]))
            ->assertRedirect();

        $record = StudentHealthRecord::where('student_id', '900000000401')->firstOrFail();
        $this->assertSame('Grade 7 / MAAYOS', $record->section);
    }

    #[Test]
    public function a_list_for_the_birth_date_gives_way_to_the_month_day_and_year(): void
    {
        $this->withSession($this->adviser())
            ->post('/adviser/store', $this->card(['birth_date' => ['1999-01-01']]))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $details = StudentHealthRecord::where('student_id', '900000000401')->firstOrFail()->student_details;
        $this->assertSame([2013, 5, 12], [(int) $details['birth_year'], (int) $details['birth_month'], (int) $details['birth_day']]);
    }

    #[Test]
    public function a_list_for_a_medicines_name_is_refused(): void
    {
        $this->withSession($this->signedIn('school_nurse'))
            ->post(route('medicine-inventory.store'), [
                'custom_name' => ['Invented Syrup'],
                'stock_quantity' => 10,
                'minimum_threshold' => 2,
                'unit' => 'bottles',
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('custom_name');

        $this->assertSame(0, Medicine::count());
    }

    #[Test]
    public function a_list_for_the_examination_date_is_not_fatal(): void
    {
        StudentHealthRecord::create([
            'school_year' => StudentHealthRecord::currentSchoolYear(),
            'institution_id' => $this->school->id,
            'student_name' => 'Malunggay, Tisoy',
            'student_id' => '900000000402',
            'section' => 'Grade 7 / MAAYOS',
            'weight' => 32.0,
            'bmi_value' => 16.3,
            'nutritional_status' => 'Normal',
        ]);

        $response = $this->withSession($this->signedIn('school_nurse', [
            'school_health_card_records' => [
                0 => ['lrn' => '900000000402', 'first_name' => 'Tisoy', 'last_name' => 'Malunggay', 'grade_level' => 'Grade 7', 'examination' => []],
            ],
        ]))->post(route('nurse.examine.save', 0), ['date_of_examination' => ['2026-12-01']]);

        $this->assertLessThan(500, $response->getStatusCode());
    }
}
