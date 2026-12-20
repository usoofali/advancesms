<?php

namespace Tests\Feature;

use App\Enums\AttendanceStatus;
use App\Enums\EnrollmentStatus;
use App\Models\AcademicSession;
use App\Models\AcademicTerm;
use App\Models\DailyAttendance;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\StudentMark;
use App\Models\Subject;
use App\Models\User;
use Database\Seeders\StandardAcademicSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeactivatedStudentExclusionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(StandardAcademicSeeder::class);
    }

    public function test_deactivated_students_are_excluded_from_counters_operations_and_reports(): void
    {
        $admin = User::where('username', 'superadmin')->firstOrFail();
        $session = AcademicSession::where('is_current', true)->firstOrFail();
        $term = AcademicTerm::where('academic_session_id', $session->id)->firstOrFail();
        $class = SchoolClass::orderBy('level_order')->firstOrFail();
        $section = Section::where('class_id', $class->id)->firstOrFail();
        $subject = Subject::firstOrFail();

        $exam = Exam::firstOrCreate(
            ['academic_session_id' => $session->id, 'academic_term_id' => $term->id],
            ['name' => 'First Term Exam', 'is_published' => true]
        );

        $baselineActiveStudents = Student::activeAccount()->count();

        // Create one active student and one deactivated student in the same class & section
        $activeUser = User::factory()->create(['name' => 'Active Student One', 'is_active' => true]);
        $activeStudent = Student::create([
            'user_id' => $activeUser->id,
            'admission_number' => 'ADM-ACT-001',
            'admission_date' => now()->toDateString(),
        ]);
        $activeEnrollment = Enrollment::create([
            'student_id' => $activeStudent->id,
            'academic_session_id' => $session->id,
            'class_id' => $class->id,
            'section_id' => $section->id,
            'status' => EnrollmentStatus::ACTIVE,
        ]);

        $inactiveUser = User::factory()->create(['name' => 'Deactivated Student Two', 'is_active' => false]);
        $inactiveStudent = Student::create([
            'user_id' => $inactiveUser->id,
            'admission_number' => 'ADM-INACT-001',
            'admission_date' => now()->toDateString(),
        ]);
        $inactiveEnrollment = Enrollment::create([
            'student_id' => $inactiveStudent->id,
            'academic_session_id' => $session->id,
            'class_id' => $class->id,
            'section_id' => $section->id,
            'status' => EnrollmentStatus::ACTIVE,
        ]);

        // Seed marks & attendance for both to verify reports still exclude the deactivated student
        foreach ([$activeEnrollment, $inactiveEnrollment] as $enrollment) {
            StudentMark::create([
                'enrollment_id' => $enrollment->id,
                'subject_id' => $subject->id,
                'exam_id' => $exam->id,
                'ca1' => 10,
                'ca2' => 10,
                'ca3' => 10,
                'exam_score' => 50,
            ]);
            DailyAttendance::create([
                'enrollment_id' => $enrollment->id,
                'attendance_date' => now()->toDateString(),
                'status' => AttendanceStatus::PRESENT,
                'recorded_by' => $admin->id,
            ]);
        }

        // 1. Dashboard & Students Directory total_students count only active accounts
        $this->actingAs($admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('stats.total_students', $baselineActiveStudents + 1));

        $this->actingAs($admin)
            ->get(route('people.students.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('stats.total_students', $baselineActiveStudents + 1));

        // 2. Daily Attendance excludes deactivated student
        $attResponse = $this->actingAs($admin)->get(route('academic.attendance.index', [
            'session_id' => $session->id,
            'class_id' => $class->id,
            'section_id' => $section->id,
            'date' => now()->toDateString(),
        ]));
        $attResponse->assertOk();
        $attIds = collect($attResponse->original->getData()['page']['props']['roster'])->pluck('enrollment_id');
        $this->assertTrue($attIds->contains($activeEnrollment->id));
        $this->assertFalse($attIds->contains($inactiveEnrollment->id));

        // 3. Marks & Assessment excludes deactivated student
        $marksResponse = $this->actingAs($admin)->get(route('academic.marks.index', [
            'session_id' => $session->id,
            'term_id' => $term->id,
            'class_id' => $class->id,
            'section_id' => $section->id,
            'subject_id' => $subject->id,
        ]));
        $marksResponse->assertOk();
        $marksIds = collect($marksResponse->original->getData()['page']['props']['gridRows'])->pluck('enrollment_id');
        $this->assertTrue($marksIds->contains($activeEnrollment->id));
        $this->assertFalse($marksIds->contains($inactiveEnrollment->id));

        // 4. Promotions excludes deactivated student from roster and blocks promotion
        $promoResponse = $this->actingAs($admin)->get(route('academic.promotions.index', [
            'session_id' => $session->id,
            'class_id' => $class->id,
            'section_id' => $section->id,
        ]));
        $promoResponse->assertOk();
        $promoIds = collect($promoResponse->original->getData()['page']['props']['enrollments'])->pluck('id');
        $this->assertTrue($promoIds->contains($activeEnrollment->id));
        $this->assertFalse($promoIds->contains($inactiveEnrollment->id));

        $nextSession = AcademicSession::create([
            'name' => '2040/2041',
            'start_date' => '2040-09-01',
            'end_date' => '2041-07-31',
            'is_current' => false,
        ]);

        $this->actingAs($admin)->post(route('academic.promotions.store'), [
            'source_session_id' => $session->id,
            'target_session_id' => $nextSession->id,
            'action' => 'promote',
            'target_class_id' => $class->id,
            'target_section_id' => $section->id,
            'student_ids' => [$inactiveStudent->id],
        ]);
        $this->assertDatabaseMissing('enrollments', [
            'student_id' => $inactiveStudent->id,
            'academic_session_id' => $nextSession->id,
        ]);

        // 5. Broadsheet excludes deactivated student
        $broadsheetResponse = $this->actingAs($admin)->get(route('academic.broadsheet.index', [
            'session_id' => $session->id,
            'term_id' => $term->id,
            'class_id' => $class->id,
            'section_id' => $section->id,
        ]));
        $broadsheetResponse->assertOk();
        $broadsheetIds = collect($broadsheetResponse->original->getData()['page']['props']['matrixRows'])->pluck('enrollment_id');
        $this->assertTrue($broadsheetIds->contains($activeEnrollment->id));
        $this->assertFalse($broadsheetIds->contains($inactiveEnrollment->id));

        // 6. Terminal Report Cards (index, batch-data, show) exclude deactivated student
        $rcIndex = $this->actingAs($admin)->get(route('academic.report-cards.index', [
            'session_id' => $session->id,
            'term_id' => $term->id,
            'class_id' => $class->id,
            'section_id' => $section->id,
        ]));
        $rcIndex->assertOk();
        $rcIds = collect($rcIndex->original->getData()['page']['props']['students']['data'])->pluck('id');
        $this->assertTrue($rcIds->contains($activeEnrollment->id));
        $this->assertFalse($rcIds->contains($inactiveEnrollment->id));

        $rcBatch = $this->actingAs($admin)->getJson(route('academic.report-cards.batch-data', [
            'session_id' => $session->id,
            'term_id' => $term->id,
            'class_id' => $class->id,
            'section_id' => $section->id,
        ]));
        $rcBatch->assertOk();
        $rcBatchIds = collect($rcBatch->json('students'))->pluck('id');
        $this->assertTrue($rcBatchIds->contains($activeEnrollment->id));
        $this->assertFalse($rcBatchIds->contains($inactiveEnrollment->id));

        $this->actingAs($admin)
            ->get(route('academic.report-cards.show', $inactiveEnrollment))
            ->assertNotFound();

        // 7. Attendance Reports excludes deactivated student
        $attReport = $this->actingAs($admin)->get(route('academic.reports.attendance', [
            'session_id' => $session->id,
            'class_id' => $class->id,
            'section_id' => $section->id,
            'date_from' => now()->subDays(7)->toDateString(),
            'date_to' => now()->toDateString(),
        ]));
        $attReport->assertOk();
        $attReportIds = collect($attReport->original->getData()['page']['props']['studentRoster'])->pluck('enrollment_id');
        $this->assertTrue($attReportIds->contains($activeEnrollment->id));
        $this->assertFalse($attReportIds->contains($inactiveEnrollment->id));
    }
}
