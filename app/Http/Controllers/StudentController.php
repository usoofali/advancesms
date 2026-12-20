<?php

namespace App\Http\Controllers;

use App\Enums\AttendanceStatus;
use App\Enums\EnrollmentStatus;
use App\Enums\Gender;
use App\Enums\UserRole;
use App\Http\Requests\ImportStudentsRequest;
use App\Http\Requests\StoreStudentRequest;
use App\Http\Requests\UpdateStudentRequest;
use App\Models\AcademicSession;
use App\Models\DailyAttendance;
use App\Models\Enrollment;
use App\Models\Guardian;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\StudentMark;
use App\Models\User;
use App\Services\SpreadsheetService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StudentController extends Controller
{
    /**
     * Display a listing of students.
     */
    public function index(Request $request): Response|StreamedResponse
    {
        if (! $request->user()?->can('students.view')) {
            abort(403, 'Unauthorized to view student directory.');
        }

        if ($request->query('export') === 'csv') {
            return $this->exportCsv($request);
        }

        $sessions = AcademicSession::query()
            ->orderByDesc('start_date')
            ->get(['id', 'name', 'is_current']);

        $activeSession = $sessions->firstWhere('is_current', true) ?? $sessions->first();

        $students = Student::query()
            ->with([
                'user:id,name,username,email,first_name,last_name,phone,gender,is_active',
                'guardian:id,name,phone,relationship',
                'currentEnrollment' => fn ($query) => $query->with([
                    'schoolClass:id,name,stage',
                    'section:id,name,capacity',
                    'academicSession:id,name,is_current',
                ]),
                'enrollments' => fn ($query) => $query->with([
                    'schoolClass:id,name,stage',
                    'section:id,name,capacity',
                    'academicSession:id,name,is_current',
                ]),
            ])
            ->withCount(['studentMarks', 'attendances', 'enrollments'])
            ->orderBy('admission_number')
            ->get();

        $classes = SchoolClass::query()
            ->with(['sections:id,class_id,name,capacity'])
            ->orderBy('level_order')
            ->get(['id', 'name', 'stage']);

        $guardians = Guardian::query()
            ->orderBy('name')
            ->get(['id', 'name', 'phone', 'relationship']);

        $activeStudents = $students->filter(fn ($s) => $s->user->is_active);

        $stats = [
            'total_students' => $activeStudents->count(),
            'active_students' => $activeStudents->count(),
            'male_students' => $activeStudents->filter(fn ($s) => $s->user->gender === Gender::MALE)->count(),
            'female_students' => $activeStudents->filter(fn ($s) => $s->user->gender === Gender::FEMALE)->count(),
            'enrolled_students' => $activeStudents->filter(fn ($s) => $s->currentEnrollment !== null)->count(),
        ];

        return Inertia::render('people/students/Index', [
            'students' => $students,
            'classes' => $classes,
            'guardians' => $guardians,
            'sessions' => $sessions,
            'activeSession' => $activeSession,
            'nextAdmissionNumber' => Student::generateNextAdmissionNumber(),
            'defaultStudentPassword' => '12345678',
            'stats' => $stats,
        ]);
    }

    /**
     * Display the specified student profile with comprehensive academic and bio records.
     */
    public function show(Request $request, Student $student): Response
    {
        if (! $request->user()?->can('students.view')) {
            abort(403, 'Unauthorized to view student profile.');
        }

        $student->load([
            'user:id,name,username,email,first_name,middle_name,last_name,phone,gender,blood_group,address,avatar,is_active,created_at',
            'guardian:id,name,phone,relationship,email,occupation,address',
            'enrollments' => fn ($q) => $q->with([
                'academicSession:id,name,is_current',
                'schoolClass:id,name,stage',
                'section:id,name,capacity',
                'previousEnrollment.schoolClass:id,name',
                'previousEnrollment.section:id,name',
                'previousEnrollment.academicSession:id,name',
            ])->orderByDesc('id'),
            'currentEnrollment' => fn ($q) => $q->with([
                'academicSession:id,name,is_current',
                'schoolClass:id,name,stage',
                'section:id,name,capacity',
                'previousEnrollment.schoolClass:id,name',
                'previousEnrollment.section:id,name',
                'previousEnrollment.academicSession:id,name',
            ]),
        ]);

        $enrollmentIds = $student->enrollments->pluck('id');

        // Load marks across student enrollments with subjects and grades
        $marks = StudentMark::query()
            ->whereIn('enrollment_id', $enrollmentIds)
            ->with([
                'subject:id,name,code',
                'grade:id,name,grade_point,remark',
                'enrollment' => fn ($q) => $q->with(['academicSession:id,name', 'schoolClass:id,name', 'section:id,name']),
            ])
            ->latest('id')
            ->get();

        // Load attendance summary and recent records
        $attendances = DailyAttendance::query()
            ->whereIn('enrollment_id', $enrollmentIds)
            ->with('enrollment.academicSession:id,name')
            ->orderByDesc('attendance_date')
            ->get();

        $totalAttendanceCount = $attendances->count();
        $presentCount = $attendances->filter(fn ($a) => $a->status === AttendanceStatus::PRESENT)->count();
        $lateCount = $attendances->filter(fn ($a) => $a->status === AttendanceStatus::LATE)->count();
        $absentCount = $attendances->filter(fn ($a) => $a->status === AttendanceStatus::ABSENT)->count();
        $attendanceRate = $totalAttendanceCount > 0
            ? round((($presentCount + ($lateCount * 0.5)) / $totalAttendanceCount) * 100, 1)
            : 100.0;

        $attendanceStats = [
            'total' => $totalAttendanceCount,
            'present' => $presentCount,
            'late' => $lateCount,
            'absent' => $absentCount,
            'rate' => $attendanceRate,
        ];

        return Inertia::render('people/students/Show', [
            'student' => $student,
            'marks' => $marks,
            'attendances' => $attendances->take(30)->values(),
            'attendanceStats' => $attendanceStats,
        ]);
    }

    /**
     * Store a newly created student in storage.
     */
    public function store(StoreStudentRequest $request): RedirectResponse
    {
        /** @var array{first_name: string, last_name: string, gender: string, email?: string|null, phone?: string|null, username?: string|null, password?: string|null, admission_number?: string|null, admission_date: string, date_of_birth?: string|null, state_of_origin?: string|null, lga?: string|null, guardian_id?: int|null, class_id?: int|null, section_id?: int|null, roll_number?: string|null} $validated */
        $validated = $request->validated();

        $admissionNumber = ! empty($validated['admission_number'])
            ? trim($validated['admission_number'])
            : Student::generateNextAdmissionNumber();

        $fullName = trim("{$validated['first_name']} {$validated['last_name']}");
        $username = ! empty($validated['username'])
            ? trim($validated['username'])
            : Student::generateStudentUsername($admissionNumber);
        $email = ! empty($validated['email'])
            ? trim($validated['email'])
            : Student::generateStudentEmail($admissionNumber);
        $password = ! empty($validated['password'])
            ? $validated['password']
            : '12345678';

        $activeSession = AcademicSession::where('is_current', true)->first();

        // Enforce section capacity check if class & section provided
        if (! empty($validated['section_id']) && $activeSession !== null) {
            $section = Section::findOrFail($validated['section_id']);
            if ($section->isFullForSession($activeSession->id)) {
                return redirect()->back()->withErrors([
                    'section_id' => "Section '{$section->name}' has reached its maximum capacity of {$section->capacity} students for this academic session.",
                ]);
            }
        }

        DB::transaction(function () use ($validated, $fullName, $username, $email, $password, $admissionNumber, $activeSession) {
            $user = User::create([
                'username' => $username,
                'name' => $fullName,
                'first_name' => $validated['first_name'],
                'last_name' => $validated['last_name'],
                'email' => $email,
                'phone' => $validated['phone'] ?? null,
                'gender' => Gender::from($validated['gender']),
                'role' => UserRole::STUDENT,
                'password' => Hash::make($password),
                'is_active' => true,
                'email_verified_at' => now(),
            ]);

            $user->assignRole(UserRole::STUDENT->value);

            $student = Student::create([
                'user_id' => $user->id,
                'guardian_id' => $validated['guardian_id'] ?? null,
                'admission_number' => $admissionNumber,
                'admission_date' => $validated['admission_date'],
                'date_of_birth' => $validated['date_of_birth'] ?? null,
                'state_of_origin' => $validated['state_of_origin'] ?? null,
                'lga' => $validated['lga'] ?? null,
            ]);

            // Automatic immediate session enrollment if class and section provided
            if (! empty($validated['class_id']) && ! empty($validated['section_id']) && $activeSession !== null) {
                Enrollment::create([
                    'student_id' => $student->id,
                    'academic_session_id' => $activeSession->id,
                    'class_id' => $validated['class_id'],
                    'section_id' => $validated['section_id'],
                    'roll_number' => $validated['roll_number'] ?? $admissionNumber,
                    'status' => EnrollmentStatus::ACTIVE,
                ]);
            }
        });

        return redirect()->back()->with('success', "Student '{$fullName}' ({$admissionNumber}) admitted and registered successfully.");
    }

    /**
     * Update the specified student in storage.
     */
    public function update(UpdateStudentRequest $request, Student $student): RedirectResponse
    {
        /** @var array{first_name: string, last_name: string, gender: string, email?: string|null, phone?: string|null, username?: string|null, is_active?: bool|null, password?: string|null, admission_number: string, admission_date: string, date_of_birth?: string|null, state_of_origin?: string|null, lga?: string|null, guardian_id?: int|null, class_id?: int|null, section_id?: int|null} $validated */
        $validated = $request->validated();

        $fullName = trim("{$validated['first_name']} {$validated['last_name']}");

        DB::transaction(function () use ($validated, $fullName, $student) {
            $user = $student->user;

            $userUpdates = [
                'name' => $fullName,
                'first_name' => $validated['first_name'],
                'last_name' => $validated['last_name'],
                'gender' => Gender::from($validated['gender']),
                'email' => $validated['email'] ?? null,
                'phone' => $validated['phone'] ?? null,
            ];

            if (! empty($validated['username'])) {
                $userUpdates['username'] = trim($validated['username']);
            }

            if (isset($validated['is_active'])) {
                $userUpdates['is_active'] = (bool) $validated['is_active'];
            }

            if (! empty($validated['password'])) {
                $userUpdates['password'] = Hash::make($validated['password']);
            }

            $user->update($userUpdates);

            $student->update([
                'admission_number' => $validated['admission_number'],
                'admission_date' => $validated['admission_date'],
                'date_of_birth' => $validated['date_of_birth'] ?? null,
                'state_of_origin' => $validated['state_of_origin'] ?? null,
                'lga' => $validated['lga'] ?? null,
                'guardian_id' => $validated['guardian_id'] ?? null,
            ]);

            // Synchronize active session enrollment if class and section provided
            if (! empty($validated['class_id']) && ! empty($validated['section_id'])) {
                $activeSession = AcademicSession::where('is_current', true)->first();

                if ($activeSession !== null) {
                    $enrollment = Enrollment::where('student_id', $student->id)
                        ->where('academic_session_id', $activeSession->id)
                        ->first();

                    if ($enrollment) {
                        $enrollment->update([
                            'class_id' => $validated['class_id'],
                            'section_id' => $validated['section_id'],
                            'roll_number' => $validated['admission_number'],
                        ]);
                    } else {
                        Enrollment::create([
                            'student_id' => $student->id,
                            'academic_session_id' => $activeSession->id,
                            'class_id' => $validated['class_id'],
                            'section_id' => $validated['section_id'],
                            'roll_number' => $validated['admission_number'],
                            'status' => EnrollmentStatus::ACTIVE,
                        ]);
                    }
                }
            }
        });

        return redirect()->back()->with('success', "Student profile for '{$fullName}' updated successfully.");
    }

    /**
     * Download a minimal student import template (CSV or Excel .xlsx) containing only required columns.
     */
    public function downloadImportTemplate(Request $request, SpreadsheetService $spreadsheet): StreamedResponse|HttpResponse
    {
        if (! $request->user()?->can('students.create')) {
            abort(403, 'Unauthorized to download student import template.');
        }

        $headers = ['first_name', 'last_name', 'gender'];
        $format = strtolower((string) $request->query('format', 'csv'));

        if ($format === 'xlsx') {
            $binary = $spreadsheet->buildXlsx([$headers], 'Students Import');

            return response($binary, 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="students_import_template.xlsx"',
                'Cache-Control' => 'no-store, no-cache',
            ]);
        }

        return response()->streamDownload(function () use ($headers) {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }

            // UTF-8 BOM for Microsoft Excel compatibility
            fprintf($handle, chr(0xEF).chr(0xBB).chr(0xBF));
            fputcsv($handle, $headers, escape: '\\');
            fclose($handle);
        }, 'students_import_template.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache',
        ]);
    }

    /**
     * Bulk import students from a CSV or Excel (.xlsx) file and enroll them into the chosen class & section.
     */
    public function import(ImportStudentsRequest $request, SpreadsheetService $spreadsheet): RedirectResponse
    {
        /** @var array{class_id: int|string, section_id: int|string, admission_date: string} $validated */
        $validated = $request->validated();

        $activeSession = AcademicSession::where('is_current', true)->first();
        if ($activeSession === null) {
            return redirect()->back()->withErrors([
                'class_id' => 'No active academic session is currently configured. Please activate an academic session first.',
            ]);
        }

        $uploadedFile = $request->file('file');
        if ($uploadedFile === null) {
            return redirect()->back()->withErrors([
                'file' => 'Please select a CSV or Excel (.xlsx) file to import.',
            ]);
        }

        try {
            $rows = $spreadsheet->parse($uploadedFile);
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->withErrors([
                'file' => $e->getMessage(),
            ]);
        }

        if (count($rows) < 2) {
            return redirect()->back()->withErrors([
                'file' => 'The uploaded file does not contain any student rows beneath the header row.',
            ]);
        }

        $columnMap = $this->mapStudentImportHeaders($rows[0]);
        $missingHeaders = array_values(array_diff(['first_name', 'last_name', 'gender'], array_keys($columnMap)));

        if ($missingHeaders !== []) {
            return redirect()->back()->withErrors([
                'file' => 'Missing required column(s): '.implode(', ', $missingHeaders).'. Required columns are: first_name, last_name, gender.',
            ]);
        }

        ['rows' => $preparedRows, 'errors' => $rowErrors] = $this->prepareStudentImportRows(
            array_slice($rows, 1),
            $columnMap,
            $spreadsheet
        );

        if ($rowErrors !== []) {
            return redirect()->back()->withErrors([
                'file' => $rowErrors[0],
                'import_rows' => implode("\n", array_slice($rowErrors, 0, 20)),
            ]);
        }

        if ($preparedRows === []) {
            return redirect()->back()->withErrors([
                'file' => 'No valid student rows were found in the uploaded file.',
            ]);
        }

        $section = Section::with('schoolClass:id,name')->findOrFail((int) $validated['section_id']);
        $currentCount = $section->activeEnrollmentCount($activeSession->id);
        $importCount = count($preparedRows);

        if (($currentCount + $importCount) > $section->capacity) {
            $remaining = max(0, $section->capacity - $currentCount);

            return redirect()->back()->withErrors([
                'section_id' => "Section '{$section->name}' only has {$remaining} remaining spot(s) (capacity: {$section->capacity}, currently enrolled: {$currentCount}), which is not enough for {$importCount} student(s).",
            ]);
        }

        $classId = (int) $validated['class_id'];
        $sectionId = (int) $validated['section_id'];
        $admissionDate = $validated['admission_date'];
        $hashedDefaultPassword = Hash::make('12345678');

        DB::transaction(function () use ($preparedRows, $activeSession, $classId, $sectionId, $admissionDate, $hashedDefaultPassword) {
            foreach ($preparedRows as $row) {
                $admissionNumber = $row['admission_number'] ?? Student::generateNextAdmissionNumber();
                $fullName = trim("{$row['first_name']} {$row['last_name']}");
                $username = Student::generateStudentUsername($admissionNumber);
                $email = Student::generateStudentEmail($admissionNumber);

                $user = User::create([
                    'username' => $username,
                    'name' => $fullName,
                    'first_name' => $row['first_name'],
                    'last_name' => $row['last_name'],
                    'email' => $email,
                    'phone' => $row['phone'],
                    'gender' => $row['gender'],
                    'role' => UserRole::STUDENT,
                    'password' => $hashedDefaultPassword,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

                $user->assignRole(UserRole::STUDENT->value);

                $student = Student::create([
                    'user_id' => $user->id,
                    'admission_number' => $admissionNumber,
                    'admission_date' => $admissionDate,
                    'date_of_birth' => $row['date_of_birth'],
                    'state_of_origin' => $row['state_of_origin'],
                    'lga' => $row['lga'],
                ]);

                Enrollment::create([
                    'student_id' => $student->id,
                    'academic_session_id' => $activeSession->id,
                    'class_id' => $classId,
                    'section_id' => $sectionId,
                    'roll_number' => $admissionNumber,
                    'status' => EnrollmentStatus::ACTIVE,
                ]);
            }
        });

        return redirect()->back()->with('success', "Imported and enrolled {$importCount} student(s) into {$section->full_name} successfully.");
    }

    /**
     * Map spreadsheet header cells to canonical student field keys.
     *
     * @param  array<int, string>  $headerRow
     * @return array<string, int>
     */
    protected function mapStudentImportHeaders(array $headerRow): array
    {
        $aliases = [
            'first_name' => 'first_name',
            'firstname' => 'first_name',
            'first' => 'first_name',
            'last_name' => 'last_name',
            'lastname' => 'last_name',
            'surname' => 'last_name',
            'last' => 'last_name',
            'gender' => 'gender',
            'sex' => 'gender',
            'admission_number' => 'admission_number',
            'admission_no' => 'admission_number',
            'adm_no' => 'admission_number',
            'date_of_birth' => 'date_of_birth',
            'dob' => 'date_of_birth',
            'state_of_origin' => 'state_of_origin',
            'state' => 'state_of_origin',
            'lga' => 'lga',
            'phone' => 'phone',
            'phone_number' => 'phone',
        ];

        $map = [];
        foreach ($headerRow as $index => $cell) {
            $normalized = strtolower(trim($cell));
            $normalized = str_replace([' ', '-'], '_', $normalized);
            $normalized = preg_replace('/[^a-z0-9_]/', '', $normalized) ?? '';

            if (isset($aliases[$normalized])) {
                $canonical = $aliases[$normalized];
                if (! isset($map[$canonical])) {
                    $map[$canonical] = $index;
                }
            }
        }

        return $map;
    }

    /**
     * Validate and normalize data rows from an uploaded student spreadsheet.
     *
     * @param  array<int, array<int, string>>  $dataRows
     * @param  array<string, int>  $columnMap
     * @return array{
     *     rows: array<int, array{
     *         first_name: string,
     *         last_name: string,
     *         gender: Gender,
     *         admission_number: string|null,
     *         date_of_birth: string|null,
     *         state_of_origin: string|null,
     *         lga: string|null,
     *         phone: string|null
     *     }>,
     *     errors: array<int, string>
     * }
     */
    protected function prepareStudentImportRows(
        array $dataRows,
        array $columnMap,
        SpreadsheetService $spreadsheet
    ): array {
        $prepared = [];
        $errors = [];
        $seenAdmissionNumbers = [];
        $suppliedAdmissionNumbers = [];

        $cellValue = static function (array $row, ?int $index): string {
            return $index !== null ? trim((string) ($row[$index] ?? '')) : '';
        };

        foreach ($dataRows as $offset => $rawRow) {
            $excelRowNumber = $offset + 2;
            $firstName = $cellValue($rawRow, $columnMap['first_name'] ?? null);
            $lastName = $cellValue($rawRow, $columnMap['last_name'] ?? null);
            $rawGender = strtolower($cellValue($rawRow, $columnMap['gender'] ?? null));
            $admissionNumber = $cellValue($rawRow, $columnMap['admission_number'] ?? null);
            $rawDob = $cellValue($rawRow, $columnMap['date_of_birth'] ?? null);
            $state = $cellValue($rawRow, $columnMap['state_of_origin'] ?? null);
            $lga = $cellValue($rawRow, $columnMap['lga'] ?? null);
            $phone = $cellValue($rawRow, $columnMap['phone'] ?? null);

            if ($firstName === '' && $lastName === '' && $rawGender === '' && $admissionNumber === '') {
                continue;
            }

            if ($firstName === '') {
                $errors[] = "Row {$excelRowNumber}: First name is required.";

                continue;
            }

            if (mb_strlen($firstName) > 100) {
                $errors[] = "Row {$excelRowNumber}: First name must not exceed 100 characters.";

                continue;
            }

            if ($lastName === '') {
                $errors[] = "Row {$excelRowNumber}: Last name is required.";

                continue;
            }

            if (mb_strlen($lastName) > 100) {
                $errors[] = "Row {$excelRowNumber}: Last name must not exceed 100 characters.";

                continue;
            }

            $gender = match ($rawGender) {
                'male', 'm', 'boy' => Gender::MALE,
                'female', 'f', 'girl' => Gender::FEMALE,
                default => null,
            };

            if ($gender === null) {
                $errors[] = "Row {$excelRowNumber}: Invalid gender '{$rawGender}'. Expected 'male' or 'female'.";

                continue;
            }

            if ($admissionNumber !== '') {
                if (mb_strlen($admissionNumber) > 50) {
                    $errors[] = "Row {$excelRowNumber}: Admission number '{$admissionNumber}' exceeds 50 characters.";

                    continue;
                }

                $admKey = strtolower($admissionNumber);
                if (isset($seenAdmissionNumbers[$admKey])) {
                    $errors[] = "Row {$excelRowNumber}: Duplicate admission number '{$admissionNumber}' found in file.";

                    continue;
                }
                $seenAdmissionNumbers[$admKey] = $excelRowNumber;
                $suppliedAdmissionNumbers[] = $admissionNumber;
            }

            $dob = null;
            if ($rawDob !== '') {
                $dob = $spreadsheet->parseDateValue($rawDob);
                if ($dob === null) {
                    $errors[] = "Row {$excelRowNumber}: Invalid date of birth '{$rawDob}'.";

                    continue;
                }
            }

            $prepared[] = [
                'first_name' => $firstName,
                'last_name' => $lastName,
                'gender' => $gender,
                'admission_number' => $admissionNumber !== '' ? $admissionNumber : null,
                'date_of_birth' => $dob,
                'state_of_origin' => $state !== '' ? mb_substr($state, 0, 100) : null,
                'lga' => $lga !== '' ? mb_substr($lga, 0, 100) : null,
                'phone' => $phone !== '' ? mb_substr($phone, 0, 30) : null,
            ];
        }

        if ($suppliedAdmissionNumbers !== []) {
            $existingAdmissions = Student::query()
                ->whereIn('admission_number', $suppliedAdmissionNumbers)
                ->pluck('admission_number')
                ->all();

            foreach ($existingAdmissions as $existingAdm) {
                $rowNum = $seenAdmissionNumbers[strtolower($existingAdm)] ?? '?';
                $errors[] = "Row {$rowNum}: Admission number '{$existingAdm}' already exists in the system.";
            }
        }

        return [
            'rows' => $prepared,
            'errors' => $errors,
        ];
    }

    /**
     * Toggle a student's login access status (activate / deactivate).
     */
    public function toggleStatus(Request $request, Student $student): RedirectResponse
    {
        if (! $request->user()?->can('students.update')) {
            abort(403, 'Unauthorized to change student login status.');
        }

        $user = $student->user;
        $newStatus = ! $user->is_active;
        $user->update(['is_active' => $newStatus]);

        $statusLabel = $newStatus ? 'activated' : 'deactivated';

        return redirect()->back()->with('success', "Student '{$user->name}' ({$student->admission_number}) has been {$statusLabel}.");
    }

    /**
     * Remove the specified student from storage.
     */
    public function destroy(Request $request, Student $student): RedirectResponse
    {
        if (! $request->user()?->can('students.delete')) {
            abort(403, 'Unauthorized to delete students.');
        }

        if (! $student->canBeDeleted()) {
            return redirect()->back()->withErrors([
                'error' => "Cannot delete student '{$student->user->name}' because active continuous assessment scores or attendance registers are tied to this profile.",
            ]);
        }

        $name = $student->user->name;
        $user = $student->user;

        DB::transaction(function () use ($student, $user) {
            $student->enrollments()->delete();
            $student->delete();
            $user->delete();
        });

        return redirect()->back()->with('success', "Student '{$name}' deleted successfully.");
    }

    /**
     * Export student directory roster as CSV with UTF-8 BOM.
     */
    protected function exportCsv(?Request $request = null): StreamedResponse
    {
        $fileName = 'students_directory_'.now()->format('Y-m-d_His').'.csv';

        $query = Student::query()
            ->with([
                'user:id,name,username,email,phone,gender,is_active',
                'guardian:id,name,phone,relationship',
                'currentEnrollment.schoolClass:id,name',
                'currentEnrollment.section:id,name',
                'currentEnrollment.academicSession:id,name',
            ])
            ->orderBy('admission_number');

        if ($request?->filled('session_id') && $request->session_id !== 'all') {
            $query->whereHas('enrollments', fn ($q) => $q->where('academic_session_id', $request->session_id));
        }

        if ($request?->filled('class_id') && $request->class_id !== 'all') {
            $query->whereHas('enrollments', fn ($q) => $q->where('class_id', $request->class_id));
        }

        if ($request?->filled('gender') && $request->gender !== 'all') {
            $query->whereHas('user', fn ($q) => $q->where('gender', $request->gender));
        }

        return response()->streamDownload(function () use ($query) {
            $handle = fopen('php://output', 'w');

            // UTF-8 BOM for Microsoft Excel compatibility
            fprintf($handle, chr(0xEF).chr(0xBB).chr(0xBF));

            // School & Metadata Header
            $schoolName = config('app.name', 'AdvanceSMS');
            fputcsv($handle, [$schoolName.' - Students Directory']);
            fputcsv($handle, ['Generated: '.now()->toDayDateTimeString()]);
            fputcsv($handle, []);

            // Column Headers
            fputcsv($handle, [
                'Admission Number',
                'Full Name',
                'Gender',
                'Current Class',
                'Current Section',
                'Current Session',
                'Guardian Name',
                'Guardian Phone',
                'Guardian Relationship',
                'Date of Birth',
                'State of Origin',
                'Status',
                'Admission Date',
            ]);

            $query->chunk(100, function ($students) use ($handle) {
                foreach ($students as $student) {
                    $gender = $student->user?->gender;
                    $genderVal = is_object($gender) && isset($gender->value) ? $gender->value : (string) $gender;

                    fputcsv($handle, [
                        $student->admission_number,
                        $student->user?->name ?? '—',
                        ucfirst($genderVal ?: '—'),
                        $student->currentEnrollment?->schoolClass?->name ?? 'Unassigned',
                        $student->currentEnrollment?->section?->name ?? '—',
                        $student->currentEnrollment?->academicSession?->name ?? '—',
                        $student->guardian?->name ?? '—',
                        $student->guardian?->phone ?? '—',
                        $student->guardian?->relationship ? ucfirst($student->guardian->relationship) : '—',
                        $student->date_of_birth?->format('Y-m-d') ?? '—',
                        $student->state_of_origin ?? '—',
                        $student->user?->is_active ? 'Active' : 'Inactive',
                        $student->admission_date?->format('Y-m-d') ?? '—',
                    ]);
                }
            });

            fclose($handle);
        }, $fileName, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache',
        ]);
    }
}
