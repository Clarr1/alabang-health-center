<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ProfessionalInformationRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('professional-information-manage') ?? false;
    }

    protected function prepareForValidation(): void
    {
        foreach (['professional_title', 'professional_credentials'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => trim(preg_replace('/\s+/u', ' ', strip_tags($this->input($field))), ' ,')]);
            }
        }
        if (is_string($this->input('professional_credentials'))) {
            $credentials = collect(explode(',', $this->input('professional_credentials')))
                ->map(fn (string $credential): string => trim($credential))
                ->filter(fn (string $credential): bool => $credential !== '')
                ->unique(fn (string $credential): string => mb_strtolower($credential))
                ->implode(', ');
            $this->merge(['professional_credentials' => $credentials]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'professional_title' => ['nullable', 'string', 'max:50', 'regex:/^[\pL\pM\pN .()\-]+$/u'],
            'professional_credentials' => ['nullable', 'string', 'max:100', 'regex:/^[\pL\pM\pN .,()\-\/]+$/u'],
        ];
    }
}
