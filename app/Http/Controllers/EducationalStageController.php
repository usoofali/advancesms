<?php

namespace App\Http\Controllers;

use App\Models\EducationalStage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class EducationalStageController extends Controller
{
    /**
     * Store a newly created educational stage.
     */
    public function store(Request $request): RedirectResponse
    {
        if (! $request->user()?->can('classes.create')) {
            abort(403, 'Unauthorized to create educational stages.');
        }

        /** @var array{name: string, school_fee?: float|int|string|null} $validated */
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'school_fee' => ['nullable', 'numeric', 'min:0', 'max:999999999.99'],
        ]);

        $slug = EducationalStage::generateUniqueSlug($validated['name']);
        $nextOrder = ((int) EducationalStage::max('sort_order')) + 1;

        $stage = EducationalStage::create([
            'name' => trim($validated['name']),
            'slug' => $slug,
            'school_fee' => $validated['school_fee'] ?? null,
            'sort_order' => $nextOrder,
        ]);

        return redirect()->back()->with('success', "Educational stage '{$stage->name}' created successfully.");
    }

    /**
     * Update the specified educational stage and its optional school fee.
     */
    public function update(Request $request, EducationalStage $educationalStage): RedirectResponse
    {
        if (! $request->user()?->can('classes.update')) {
            abort(403, 'Unauthorized to update educational stages.');
        }

        /** @var array{name: string, school_fee?: float|int|string|null} $validated */
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'school_fee' => ['nullable', 'numeric', 'min:0', 'max:999999999.99'],
        ]);

        $educationalStage->update([
            'name' => trim($validated['name']),
            'school_fee' => $validated['school_fee'] ?? null,
        ]);

        return redirect()->back()->with('success', "Educational stage '{$educationalStage->name}' updated successfully.");
    }

    /**
     * Remove the specified educational stage if no classes are assigned to it.
     */
    public function destroy(Request $request, EducationalStage $educationalStage): RedirectResponse
    {
        if (! $request->user()?->can('classes.delete')) {
            abort(403, 'Unauthorized to delete educational stages.');
        }

        if ($educationalStage->classes()->exists()) {
            return redirect()->back()->withErrors([
                'error' => "Cannot delete stage '{$educationalStage->name}' because one or more classes are currently assigned to it.",
            ]);
        }

        $name = $educationalStage->name;
        $educationalStage->delete();

        return redirect()->back()->with('success', "Educational stage '{$name}' deleted successfully.");
    }
}
