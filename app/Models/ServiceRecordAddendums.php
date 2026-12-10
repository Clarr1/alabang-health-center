<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

trait ServiceRecordAddendums
{
    public function addendums(): HasMany
    {
        return $this->hasMany(MedicalRecordAddendum::class, $this instanceof PrenatalRecord ? 'prenatal_record_id' : 'vaccine_record_id')
            ->orderBy('created_at')->orderBy('id');
    }

    public function vitalSign(): HasOne
    {
        return $this->hasOne(VitalSign::class, 'queue_id', 'queue_id');
    }

    public function effectiveValue(string $field, mixed $original = null): mixed
    {
        $this->loadMissing('addendums');
        $correction = $this->addendums->where('addendum_type', 'correction')->where('status', 'approved')
            ->where('corrected_field', $field)->sortByDesc('id')->sortByDesc('created_at')->first();

        return $correction?->corrected_value ?? $original;
    }

    /** @return array<string, mixed> */
    public function effectiveFormData(): array
    {
        $data = $this->form_data ?? [];
        $this->loadMissing('addendums');
        foreach ($this->addendums->where('addendum_type', 'correction')->where('status', 'approved')->sortBy('id')->sortBy('created_at') as $addendum) {
            if (str_starts_with($addendum->corrected_field, 'form_data.')) {
                $path = substr($addendum->corrected_field, 10);
                $value = $addendum->corrected_value;
                if (is_array(data_get($data, $path))) {
                    $value = json_decode($value, true) ?? $value;
                }
                data_set($data, $path, $value);
            }
        }

        return $data;
    }
}
