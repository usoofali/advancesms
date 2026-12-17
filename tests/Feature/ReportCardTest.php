<?php

namespace Tests\Feature;

use App\Enums\AttendanceStatus;
use App\Enums\EnrollmentStatus;
use App\Enums\UserRole;
use App\Models\AcademicSession;
use App\Models\AcademicTerm;
use App\Models\DailyAttendance;
use App\Models\EducationalStage;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\SchoolClass;
use App\Models\SchoolSetting;
use App\Models\Section;
use App\Models\Student;
use App\Models\StudentMark;
use App\Models\Subject;
use App\Models\User;
use Database\Seeders\StandardAcademicSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportCardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(StandardAcademicSeeder::class);
    }

    public function test_guests_cannot_view_report_cards_directory(): void
    {
        $this->get(route('academic.report-cards.index'))->assertRedirect(route('login'));
    }

    public function test_unauthorized_users_cannot_access_report_cards(): void
    {
        $studentUser = User::factory()->create([
            'role' => UserRole::STUDENT,
            'email_verified_at' => now(),
        ]);
        $studentUser->assignRole(UserRole::STUDENT->value);

        // Student role only has report_card.view if tailored, but let's check
        $guestLikeUser = User::factory()->create();

        $this->actingAs($guestLikeUser)
            ->get(route('academic.report-cards.index'))
            ->assertForbidden();
    }

    public function test_authorized_user_can_view_report_cards_directory_with_pagination(): void
    {
        $admin = User::where('username', 'superadmin')->firstOrFail();

        $response = $this->actingAs($admin)->get(route('academic.report-cards.index'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('academic/reports/ReportCardIndex')
            ->has('sessions')
            ->has('classes')
            ->has('selectedSessionId')
            ->has('selectedTermId')
            ->has('selectedClassId')
            ->has('selectedSectionId')
            ->has('students.data')
            ->has('students.per_page')
            ->has('students.total')
        );
    }

    public function test_authorized_user_can_view_individual_printable_report_card(): void
    {
        $admin = User::where('username', 'superadmin')->firstOrFail();
        $session = AcademicSession::where('is_current', true)->firstOrFail();
        $term = AcademicTerm::where('academic_session_id', $session->id)->where('is_current', true)->firstOrFail();
        $class = SchoolClass::firstOrFail();
        $section = Section::where('class_id', $class->id)->firstOrFail();
        $subject = Subject::firstOrFail();

        $exam = Exam::firstOrCreate(
            [
                'academic_session_id' => $session->id,
                'academic_term_id' => $term->id,
            ],
            [
                'name' => 'Report Card Examination',
                'max_ca1' => 10,
                'max_ca2' => 10,
                'max_ca3' => 10,
                'max_exam' => 70,
            ]
        );

        $user = User::factory()->create(['role' => UserRole::STUDENT]);
        $student = Student::create([
            'user_id' => $user->id,
            'admission_number' => 'SMS/RC/001',
            'admission_date' => now()->toDateString(),
        ]);
        $enrollment = Enrollment::create([
            'student_id' => $student->id,
            'academic_session_id' => $session->id,
            'class_id' => $class->id,
            'section_id' => $section->id,
            'status' => EnrollmentStatus::ACTIVE,
        ]);

        // Create mark
        StudentMark::create([
            'enrollment_id' => $enrollment->id,
            'subject_id' => $subject->id,
            'exam_id' => $exam->id,
            'ca1' => 8,
            'ca2' => 9,
            'ca3' => 8,
            'exam_score' => 55,
            'teacher_comment' => 'Great performance',
        ]);

        // Create attendance
        DailyAttendance::create([
            'enrollment_id' => $enrollment->id,
            'attendance_date' => now()->toDateString(),
            'status' => AttendanceStatus::PRESENT,
            'recorded_by' => $admin->id,
        ]);

        $response = $this->actingAs($admin)->get(route('academic.report-cards.show', [
            'enrollment' => $enrollment->id,
            'term_id' => $term->id,
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('academic/reports/ReportCard')
            ->where('enrollment.id', $enrollment->id)
            ->where('enrollment.student.name', $user->name)
            ->where('marks.0.is_absent', false)
            ->where('summary.total_score_obtained', 80)
            ->where('summary.terminal_average', 80)
            ->where('attendance.days_present', 1)
            ->where('attendance.total_school_days', 1)
            ->where('attendance.attendance_rate', 100)
            ->has('school.name')
            ->has('grades')
            ->has('remarks.teacher')
            ->has('remarks.principal')
        );
    }

    public function test_marks_with_zero_or_null_scores_are_flagged_as_absent(): void
    {
        $admin = User::where('username', 'superadmin')->firstOrFail();
        $session = AcademicSession::where('is_current', true)->firstOrFail();
        $term = AcademicTerm::where('academic_session_id', $session->id)->where('is_current', true)->firstOrFail();
        $class = SchoolClass::firstOrFail();
        $section = Section::where('class_id', $class->id)->firstOrFail();
        $subject = Subject::firstOrFail();

        $exam = Exam::firstOrCreate(
            [
                'academic_session_id' => $session->id,
                'academic_term_id' => $term->id,
            ],
            [
                'name' => 'Report Card Examination',
                'max_ca1' => 10,
                'max_ca2' => 10,
                'max_ca3' => 10,
                'max_exam' => 70,
            ]
        );

        $user = User::factory()->create(['role' => UserRole::STUDENT]);
        $student = Student::create([
            'user_id' => $user->id,
            'admission_number' => 'SMS/RC/002',
            'admission_date' => now()->toDateString(),
        ]);
        $enrollment = Enrollment::create([
            'student_id' => $student->id,
            'academic_session_id' => $session->id,
            'class_id' => $class->id,
            'section_id' => $section->id,
            'status' => EnrollmentStatus::ACTIVE,
        ]);

        // Create absent mark (all zero or null, but with erroneous teacher_comment)
        StudentMark::create([
            'enrollment_id' => $enrollment->id,
            'subject_id' => $subject->id,
            'exam_id' => $exam->id,
            'ca1' => 0,
            'ca2' => 0,
            'ca3' => 0,
            'exam_score' => 0,
            'total_score' => 0,
            'teacher_comment' => 'Excellent work!',
        ]);

        $response = $this->actingAs($admin)->get(route('academic.report-cards.show', [
            'enrollment' => $enrollment->id,
            'term_id' => $term->id,
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('academic/reports/ReportCard')
            ->where('marks.0.is_absent', true)
            ->where('marks.0.grade', 'ABS')
            ->where('marks.0.remark', 'Absent')
            ->where('marks.0.teacher_comment', 'Absent')
            ->where('remarks.principal', 'Candidate was absent from the terminal examination.')
            ->where('remarks.teacher', 'Candidate was absent from continuous assessments and examinations.')
        );
    }

    public function test_report_card_respects_school_setting_for_attendance_visibility(): void
    {
        $admin = User::where('username', 'superadmin')->firstOrFail();
        $session = AcademicSession::where('is_current', true)->firstOrFail();
        $class = SchoolClass::firstOrFail();
        $section = Section::where('class_id', $class->id)->firstOrFail();

        $studentUser = User::factory()->create(['role' => UserRole::STUDENT]);
        $student = Student::create([
            'user_id' => $studentUser->id,
            'admission_number' => 'ATT-SET-001',
            'admission_date' => '2026-09-01',
        ]);

        $enrollment = Enrollment::create([
            'student_id' => $student->id,
            'academic_session_id' => $session->id,
            'class_id' => $class->id,
            'section_id' => $section->id,
            'status' => EnrollmentStatus::ACTIVE,
        ]);

        // Enabled by default
        $this->actingAs($admin)
            ->get(route('academic.report-cards.show', $enrollment))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('school.show_report_card_attendance', true)
            );

        // Toggle off via school settings endpoint
        $settings = SchoolSetting::current();
        $this->actingAs($admin)
            ->post(route('school-settings.update'), [
                'school_name' => $settings->school_name,
                'school_code' => $settings->school_code,
                'currency_symbol' => $settings->currency_symbol,
                'currency_code' => $settings->currency_code,
                'show_report_card_attendance' => false,
            ])
            ->assertRedirect();

        $this->assertFalse(SchoolSetting::current()->show_report_card_attendance);

        $this->actingAs($admin)
            ->get(route('academic.report-cards.show', $enrollment))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('school.show_report_card_attendance', false)
            );
    }

    public function test_class_highest_and_lowest_averages_are_rounded_to_two_decimal_places(): void
    {
        $admin = User::where('username', 'superadmin')->firstOrFail();
        $session = AcademicSession::where('is_current', true)->firstOrFail();
        $term = AcademicTerm::where('academic_session_id', $session->id)->where('is_current', true)->firstOrFail();
        $class = SchoolClass::firstOrFail();
        $section = Section::where('class_id', $class->id)->firstOrFail();

        $subjects = Subject::take(3)->get();
        if ($subjects->count() < 3) {
            for ($i = $subjects->count(); $i < 3; $i++) {
                $subjects->push(Subject::create([
                    'name' => "Round Test Subject {$i}",
                    'code' => "RTS{$i}",
                ]));
            }
        }

        $exam = Exam::firstOrCreate(
            ['academic_session_id' => $session->id, 'academic_term_id' => $term->id],
            ['name' => 'Round Test Exam', 'is_published' => true]
        );

        $highUser = User::factory()->create(['role' => UserRole::STUDENT]);
        $highStudent = Student::create([
            'user_id' => $highUser->id,
            'admission_number' => 'RND-HIGH-01',
            'admission_date' => '2026-09-01',
        ]);
        $highEnrollment = Enrollment::create([
            'student_id' => $highStudent->id,
            'academic_session_id' => $session->id,
            'class_id' => $class->id,
            'section_id' => $section->id,
            'status' => EnrollmentStatus::ACTIVE,
        ]);

        $lowUser = User::factory()->create(['role' => UserRole::STUDENT]);
        $lowStudent = Student::create([
            'user_id' => $lowUser->id,
            'admission_number' => 'RND-LOW-01',
            'admission_date' => '2026-09-01',
        ]);
        $lowEnrollment = Enrollment::create([
            'student_id' => $lowStudent->id,
            'academic_session_id' => $session->id,
            'class_id' => $class->id,
            'section_id' => $section->id,
            'status' => EnrollmentStatus::ACTIVE,
        ]);

        // 232 / 3 = 77.333333... -> 77.33
        foreach ([50, 47, 45] as $idx => $examScore) {
            StudentMark::create([
                'enrollment_id' => $highEnrollment->id,
                'subject_id' => $subjects[$idx]->id,
                'exam_id' => $exam->id,
                'ca1' => 10,
                'ca2' => 10,
                'ca3' => 10,
                'exam_score' => $examScore,
            ]);
        }

        // 152 / 3 = 50.666666... -> 50.67
        foreach ([30, 30, 32] as $idx => $examScore) {
            StudentMark::create([
                'enrollment_id' => $lowEnrollment->id,
                'subject_id' => $subjects[$idx]->id,
                'exam_id' => $exam->id,
                'ca1' => 10,
                'ca2' => 10,
                'ca3' => 0,
                'exam_score' => $examScore,
            ]);
        }

        $this->actingAs($admin)
            ->get(route('academic.report-cards.show', $highEnrollment))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('summary.highest_class_average', 77.33)
                ->where('summary.lowest_class_average', 50.67)
            );

        $batchResponse = $this->actingAs($admin)->getJson(route('academic.report-cards.batch-data', [
            'session_id' => $session->id,
            'term_id' => $term->id,
            'class_id' => $class->id,
            'section_id' => $section->id,
        ]));

        $batchResponse->assertOk();
        $this->assertSame(77.33, $batchResponse->json('highest_class_average'));
        $this->assertSame(50.67, $batchResponse->json('lowest_class_average'));
    }

    public function test_show_resolves_default_next_term_and_available_terms_with_optional_school_fee(): void
    {
        $admin = User::where('username', 'superadmin')->firstOrFail();

        $session = AcademicSession::create([
            'name' => '2035/2036',
            'start_date' => '2035-09-01',
            'end_date' => '2036-07-31',
            'is_current' => false,
        ]);

        $firstTerm = AcademicTerm::create([
            'academic_session_id' => $session->id,
            'name' => 'First Term',
            'term_number' => 1,
            'start_date' => '2035-09-08',
            'end_date' => '2035-12-12',
            'is_current' => false,
        ]);

        $secondTerm = AcademicTerm::create([
            'academic_session_id' => $session->id,
            'name' => 'Second Term',
            'term_number' => 2,
            'start_date' => '2036-01-12',
            'end_date' => '2036-04-03',
            'is_current' => false,
        ]);

        $thirdTerm = AcademicTerm::create([
            'academic_session_id' => $session->id,
            'name' => 'Third Term',
            'term_number' => 3,
            'start_date' => '2036-04-27',
            'end_date' => '2036-07-24',
            'is_current' => false,
        ]);

        $nextSession = AcademicSession::create([
            'name' => '2036/2037',
            'start_date' => '2036-09-01',
            'end_date' => '2037-07-31',
            'is_current' => false,
        ]);

        $nextSessionFirstTerm = AcademicTerm::create([
            'academic_session_id' => $nextSession->id,
            'name' => 'First Term',
            'term_number' => 1,
            'start_date' => '2036-09-07',
            'end_date' => '2036-12-11',
            'is_current' => false,
        ]);

        $class = SchoolClass::firstOrFail();
        EducationalStage::where('slug', $class->stage)->update(['school_fee' => '45000.00']);
        $section = Section::where('class_id', $class->id)->firstOrFail();
        $studentUser = User::factory()->create(['name' => 'Next Term Test Student', 'gender' => 'male']);
        $student = Student::create([
            'user_id' => $studentUser->id,
            'admission_number' => 'ADM-NEXT-001',
            'admission_date' => now()->toDateString(),
        ]);

        $enrollment = Enrollment::create([
            'student_id' => $student->id,
            'academic_session_id' => $session->id,
            'class_id' => $class->id,
            'section_id' => $section->id,
            'status' => EnrollmentStatus::ACTIVE,
        ]);

        // First Term should auto-resolve Second Term and include class stage school_fee
        $this->actingAs($admin)
            ->get(route('academic.report-cards.show', ['enrollment' => $enrollment, 'term_id' => $firstTerm->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('defaultNextTermId', $secondTerm->id)
                ->where('enrollment.class_school_fee', '45000.00')
                ->where('term.start_date', '2035-09-08')
                ->where('school.currency_symbol', SchoolSetting::current()->currency_symbol ?: '₦')
                ->has('availableTerms')
            );

        // Third Term should auto-resolve next session's First Term
        $this->actingAs($admin)
            ->get(route('academic.report-cards.show', ['enrollment' => $enrollment, 'term_id' => $thirdTerm->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('defaultNextTermId', $nextSessionFirstTerm->id)
            );

        // Explicit next_term_id=none hides next term by default
        $this->actingAs($admin)
            ->get(route('academic.report-cards.show', ['enrollment' => $enrollment, 'term_id' => $firstTerm->id, 'next_term_id' => 'none']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('defaultNextTermId', null)
            );
    }

    public function test_promoted_and_repeated_students_appear_in_broadsheet_and_report_cards_while_withdrawn_are_excluded(): void
    {
        $admin = User::where('username', 'superadmin')->firstOrFail();
        $session = AcademicSession::where('is_current', true)->firstOrFail();
        $term = AcademicTerm::where('academic_session_id', $session->id)->firstOrFail();
        $class = SchoolClass::firstOrFail();
        $section = Section::where('class_id', $class->id)->firstOrFail();

        $exam = Exam::firstOrCreate(
            ['academic_session_id' => $session->id, 'academic_term_id' => $term->id],
            ['name' => 'First Term Exam', 'is_published' => true]
        );
        $subject = Subject::firstOrFail();

        $created = [];
        foreach ([
            EnrollmentStatus::ACTIVE,
            EnrollmentStatus::PROMOTED,
            EnrollmentStatus::REPEATED,
            EnrollmentStatus::WITHDRAWN,
        ] as $idx => $status) {
            $user = User::factory()->create(['name' => "Status Student {$status->value}"]);
            $student = Student::create([
                'user_id' => $user->id,
                'admission_number' => "ADM-STAT-{$idx}",
                'admission_date' => now()->toDateString(),
            ]);
            $enrollment = Enrollment::create([
                'student_id' => $student->id,
                'academic_session_id' => $session->id,
                'class_id' => $class->id,
                'section_id' => $section->id,
                'status' => $status,
            ]);
            StudentMark::create([
                'enrollment_id' => $enrollment->id,
                'subject_id' => $subject->id,
                'exam_id' => $exam->id,
                'ca1' => 10,
                'ca2' => 10,
                'ca3' => 10,
                'exam_score' => 50,
            ]);
            $created[$status->value] = $enrollment;
        }

        // Report Card index includes active, promoted, repeated; excludes withdrawn
        $indexResponse = $this->actingAs($admin)->get(route('academic.report-cards.index', [
            'session_id' => $session->id,
            'term_id' => $term->id,
            'class_id' => $class->id,
            'section_id' => $section->id,
        ]));
        $indexResponse->assertOk();
        $indexIds = collect($indexResponse->original->getData()['page']['props']['students']['data'])->pluck('id');
        $this->assertTrue($indexIds->contains($created['active']->id));
        $this->assertTrue($indexIds->contains($created['promoted']->id));
        $this->assertTrue($indexIds->contains($created['repeated']->id));
        $this->assertFalse($indexIds->contains($created['withdrawn']->id));

        // Batch data includes active, promoted, repeated; excludes withdrawn
        $batchResponse = $this->actingAs($admin)->getJson(route('academic.report-cards.batch-data', [
            'session_id' => $session->id,
            'term_id' => $term->id,
            'class_id' => $class->id,
            'section_id' => $section->id,
        ]));
        $batchResponse->assertOk();
        $batchIds = collect($batchResponse->json('students'))->pluck('id');
        $this->assertTrue($batchIds->contains($created['active']->id));
        $this->assertTrue($batchIds->contains($created['promoted']->id));
        $this->assertTrue($batchIds->contains($created['repeated']->id));
        $this->assertFalse($batchIds->contains($created['withdrawn']->id));

        // Broadsheet includes active, promoted, repeated; excludes withdrawn
        $broadsheetResponse = $this->actingAs($admin)->get(route('academic.broadsheet.index', [
            'session_id' => $session->id,
            'term_id' => $term->id,
            'class_id' => $class->id,
            'section_id' => $section->id,
        ]));
        $broadsheetResponse->assertOk();
        $broadsheetIds = collect($broadsheetResponse->original->getData()['page']['props']['matrixRows'])->pluck('enrollment_id');
        $this->assertTrue($broadsheetIds->contains($created['active']->id));
        $this->assertTrue($broadsheetIds->contains($created['promoted']->id));
        $this->assertTrue($broadsheetIds->contains($created['repeated']->id));
        $this->assertFalse($broadsheetIds->contains($created['withdrawn']->id));
    }
}
