<?php

namespace App\Http\Requests;

use App\Models\AcademicSession;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class PromoteStudentsRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('enrollments.promote') ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $targetClassId = (int) $this->input('target_class_id');

        return [
            'source_session_id' => ['required', 'exists:academic_sessions,id'],
            'target_session_id' => ['required_unless:action,graduate', 'nullable', 'exists:academic_sessions,id', 'different:source_session_id'],
            'action' => ['required', 'string', 'in:promote,repeat,graduate'],
            'target_class_id' => ['required_unless:action,graduate', 'nullable', 'exists:classes,id'],
            'target_section_id' => [
                'required_unless:action,graduate',
                'nullable',
                Rule::when(
                    $this->input('action') !== 'graduate' && $this->filled('target_class_id'),
                    Rule::exists('sections', 'id')->where('class_id', $targetClassId),
                    'exists:sections,id'
                ),
            ],
            'student_ids' => ['required', 'array', 'min:1'],
            'student_ids.*' => ['required', 'integer', 'exists:students,id'],
        ];
    }

    /**
     * Configure additional validation checks to prevent backwards promotion into past sessions.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($this->input('action') === 'graduate') {
                    return;
                }

                $sourceId = (int) $this->input('source_session_id');
                $targetId = (int) $this->input('target_session_id');
                if ($sourceId <= 0 || $targetId <= 0 || $sourceId === $targetId) {
                    return;
                }

                $source = AcademicSession::find($sourceId);
                $target = AcademicSession::find($targetId);
                if (! $source || ! $target) {
                    return;
                }

                $isForward = $target->start_date->gt($source->start_date)
                    || ($target->start_date->eq($source->start_date) && $target->id > $source->id);

                if (! $isForward) {
                    $validator->errors()->add(
                        'target_session_id',
                        "Cannot promote or repeat students backwards from '{$source->name}' into an older session ('{$target->name}'). To correct a class placement within the same session, edit the student's class in Student Enrollments."
                    );
                }
            },
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'target_session_id.different' => 'Target academic session must be different from the source session.',
            'target_class_id.required_unless' => 'Target class is required when promoting or repeating students.',
            'target_section_id.required_unless' => 'Target section is required when promoting or repeating students.',
            'student_ids.required' => 'Please select at least one student to promote, repeat, or graduate.',
            'student_ids.min' => 'Please select at least one student to promote, repeat, or graduate.',
        ];
    }
}
