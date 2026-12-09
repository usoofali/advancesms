<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ImportStudentsRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('students.create') ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'class_id' => ['required', 'integer', 'exists:classes,id'],
            'section_id' => [
                'required',
                'integer',
                Rule::when(
                    $this->filled('class_id'),
                    Rule::exists('sections', 'id')->where('class_id', (int) $this->input('class_id')),
                    'exists:sections,id'
                ),
            ],
            'admission_date' => ['required', 'date'],
            'file' => ['required', 'file', 'extensions:csv,xlsx', 'max:5120'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'class_id.required' => 'Please select a target class for enrollment.',
            'section_id.required' => 'Please select a target section for enrollment.',
            'section_id.exists' => 'The selected section does not belong to the chosen class.',
            'file.required' => 'Please select a CSV or Excel (.xlsx) file to import.',
            'file.extensions' => 'Only CSV (.csv) and Excel (.xlsx) files are supported.',
        ];
    }
}
