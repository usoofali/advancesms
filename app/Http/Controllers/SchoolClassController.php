<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreSchoolClassRequest;
use App\Http\Requests\UpdateSchoolClassRequest;
use App\Models\AcademicSession;
use App\Models\EducationalStage as EducationalStageModel;
use App\Models\SchoolClass;
use App\Models\SchoolSetting;
use App\Models\Section;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class SchoolClassController extends Controller
{
    /**
     * Display a listing of classes and their sections.
     */
    public function index(Request $request): Response
    {
        if (! $request->user()?->can('classes.view')) {
            abort(403, 'Unauthorized to view academic classes and sections.');
        }

        $currentSessionId = AcademicSession::current()?->id;
        $enrollmentScope = fn ($query) => $query
            ->withActiveStudent()
            ->when(
                $currentSessionId !== null,
                fn ($q) => $q->where('academic_session_id', $currentSessionId)
            );

        $classes = SchoolClass::query()
            ->with([
                'educationalStage:id,name,slug,school_fee,sort_order',
                'sections' => fn ($query) => $query
                    ->withCount(['enrollments' => $enrollmentScope])
                    ->orderBy('name'),
            ])
            ->withCount([
                'enrollments' => $enrollmentScope,
                'subjects',
                'teacherSubjectAssignments',
            ])
            ->orderBy('level_order')
            ->get();

        $educationalStages = EducationalStageModel::query()
            ->withCount('classes')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'name', 'slug', 'school_fee', 'sort_order']);

        $stages = $educationalStages->map(fn (EducationalStageModel $stage): array => [
            'value' => $stage->slug,
            'label' => $stage->name,
        ])->values()->all();

        $stats = [
            'total_classes' => $classes->count(),
            'total_sections' => Section::count(),
            'total_stages' => $educationalStages->count(),
        ];

        $currencySymbol = SchoolSetting::current()->currency_symbol ?: '₦';

        return Inertia::render('academic/classes/Index', [
            'classes' => $classes,
            'stats' => $stats,
            'stages' => $stages,
            'educationalStages' => $educationalStages,
            'currencySymbol' => $currencySymbol,
        ]);
    }

    /**
     * Store a newly created class in storage.
     */
    public function store(StoreSchoolClassRequest $request): RedirectResponse
    {
        /** @var array{name: string, stage: string, level_order?: int|null, position_mode?: string|null, relative_class_id?: int|null, create_sections?: bool, initial_sections?: string|null, section_capacity?: int|null} $validated */
        $validated = $request->validated();

        $createSections = $validated['create_sections'] ?? false;
        $capacity = $validated['section_capacity'] ?? 50;
        $initialSectionsInput = $validated['initial_sections'] ?? null;
        $targetOrder = $this->resolveTargetOrder($validated);

        DB::transaction(function () use ($validated, $targetOrder, $createSections, $capacity, $initialSectionsInput) {
            EducationalStageModel::ensureExistsForSlug($validated['stage']);

            SchoolClass::query()
                ->where('level_order', '>=', $targetOrder)
                ->increment('level_order');

            $class = SchoolClass::create([
                'name' => $validated['name'],
                'stage' => $validated['stage'],
                'level_order' => $targetOrder,
            ]);

            SchoolClass::resequence();

            if ($createSections && ! empty($initialSectionsInput)) {
                $sectionNames = array_filter(
                    array_map('trim', explode(',', $initialSectionsInput)),
                    fn ($name) => $name !== ''
                );

                foreach (array_unique($sectionNames) as $secName) {
                    Section::create([
                        'class_id' => $class->id,
                        'name' => $secName,
                        'capacity' => $capacity,
                    ]);
                }
            }
        });

        return redirect()->back()->with('success', "Academic class '{$validated['name']}' registered successfully.");
    }

    /**
     * Update the specified class in storage.
     */
    public function update(UpdateSchoolClassRequest $request, SchoolClass $class): RedirectResponse
    {
        /** @var array{name: string, stage: string, level_order?: int|null, position_mode?: string|null, relative_class_id?: int|null} $validated */
        $validated = $request->validated();
        $targetOrder = $this->resolveTargetOrder($validated, $class->id);

        DB::transaction(function () use ($class, $validated, $targetOrder) {
            EducationalStageModel::ensureExistsForSlug($validated['stage']);

            if ($class->level_order !== $targetOrder) {
                SchoolClass::query()
                    ->where('id', '!=', $class->id)
                    ->where('level_order', '>=', $targetOrder)
                    ->increment('level_order');

                $class->level_order = $targetOrder;
            }

            $class->name = $validated['name'];
            $class->stage = $validated['stage'];
            $class->save();

            SchoolClass::resequence();
        });

        return redirect()->back()->with('success', "Academic class '{$class->name}' updated successfully.");
    }

    /**
     * Remove the specified class from storage.
     */
    public function destroy(Request $request, SchoolClass $class): RedirectResponse
    {
        if (! $request->user()?->can('classes.delete')) {
            abort(403, 'Unauthorized to delete academic classes.');
        }

        if (! $class->canBeDeleted()) {
            return redirect()->back()->with('error', 'Cannot delete this class because it contains active student enrollments, assigned subjects, or teacher allocations.');
        }

        $className = $class->name;

        DB::transaction(function () use ($class) {
            $class->delete();
            SchoolClass::resequence();
        });

        return redirect()->back()->with('success', "Academic class '{$className}' deleted successfully.");
    }

    /**
     * Resolve target progression level order from position directives.
     *
     * @param  array{name: string, stage: string, level_order?: int|null, position_mode?: string|null, relative_class_id?: int|null}  $validated
     */
    private function resolveTargetOrder(array $validated, ?int $currentClassId = null): int
    {
        $positionMode = $validated['position_mode'] ?? 'custom';
        $relativeClassId = isset($validated['relative_class_id']) ? (int) $validated['relative_class_id'] : null;
        $providedOrder = isset($validated['level_order']) ? (int) $validated['level_order'] : null;

        if ($positionMode === 'start') {
            return 1;
        }

        if ($positionMode === 'end') {
            $maxOrder = SchoolClass::query()
                ->when($currentClassId, fn ($q) => $q->where('id', '!=', $currentClassId))
                ->max('level_order');

            return ($maxOrder !== null ? (int) $maxOrder : 0) + 1;
        }

        if ($positionMode === 'before' && $relativeClassId) {
            $relative = SchoolClass::find($relativeClassId);
            if ($relative) {
                return (int) $relative->level_order;
            }
        }

        if ($positionMode === 'after' && $relativeClassId) {
            $relative = SchoolClass::find($relativeClassId);
            if ($relative) {
                return (int) $relative->level_order + 1;
            }
        }

        if ($providedOrder !== null) {
            return max(1, $providedOrder);
        }

        $maxOrder = SchoolClass::query()
            ->when($currentClassId, fn ($q) => $q->where('id', '!=', $currentClassId))
            ->max('level_order');

        return ($maxOrder !== null ? (int) $maxOrder : 0) + 1;
    }
}
