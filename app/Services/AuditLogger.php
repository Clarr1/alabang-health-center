<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Diagnosis;
use App\Models\FollowUp;
use App\Models\Household;
use App\Models\ImmunizationDose;
use App\Models\MedicalRecord;
use App\Models\MedicalRecordAddendum;
use App\Models\PatientCondition;
use App\Models\PatientInformation;
use App\Models\PatientProfile;
use App\Models\Queue;
use App\Models\SurveillanceAlert;
use App\Models\SurveillanceAlertReview;
use App\Models\SurveillanceSetting;
use App\Models\SyndromeCategory;
use App\Models\SyndromeRuleVersion;
use App\Models\User;
use App\Models\VitalSign;
use Illuminate\Database\Eloquent\Model;

class AuditLogger
{
    /** @param array<string, int> $counts */
    public function recordMedicalExport(array $counts): void
    {
        $actor = auth()->user();
        AuditLog::forceCreate([
            'user_id' => $actor->getKey(), 'user_name' => $actor->name,
            'action' => 'EXPORT', 'module' => 'Medical Records',
            'record_type' => 'MedicalRecord', 'record_id' => null,
            'record_description' => 'Generated medical records Excel export',
            'changed_fields' => [], 'previous_values' => [], 'new_values' => ['record_counts' => $counts],
            'created_at' => now(),
        ]);
    }

    public function recordPatientExport(int $count): void
    {
        $actor = auth()->user();
        AuditLog::forceCreate([
            'user_id' => $actor->getKey(), 'user_name' => $actor->name,
            'action' => 'EXPORT', 'module' => 'Patient Management',
            'record_type' => 'PatientInformation', 'record_id' => null,
            'record_description' => 'Generated patient records Excel export',
            'changed_fields' => [], 'previous_values' => [], 'new_values' => ['patient_count' => $count],
            'created_at' => now(),
        ]);
    }

    /** @var array<int, string> */
    private const IGNORED_FIELDS = [
        'created_at',
        'updated_at',
        'password',
        'password_confirmation',
        'remember_token',
        'token',
        'api_token',
        'access_token',
        'secret',
        'sms',
        'sms_notification',
        'email_notifications',
    ];

    /** @var array<class-string<Model>, string> */
    private const MODULES = [
        PatientInformation::class => 'Patient Management',
        PatientProfile::class => 'Patient Management',
        Household::class => 'Family Records',
        PatientCondition::class => 'Patient Management',
        ImmunizationDose::class => 'Patient Management',
        Queue::class => 'Queue Management',
        VitalSign::class => 'Medical',
        MedicalRecord::class => 'Medical',
        MedicalRecordAddendum::class => 'Medical Records',
        FollowUp::class => 'Follow-ups',
        Diagnosis::class => 'Diagnosis Management',
        SyndromeCategory::class => 'Syndromic Surveillance',
        SyndromeRuleVersion::class => 'Syndromic Surveillance',
        SurveillanceSetting::class => 'Syndromic Surveillance',
        SurveillanceAlert::class => 'Syndromic Surveillance',
        SurveillanceAlertReview::class => 'Syndromic Surveillance',
        User::class => 'User & Roles',
    ];

    /** @param array<string, mixed> $original @param array<string, mixed> $changes */
    public function recordUpdate(Model $model, array $original, array $changes): void
    {
        $changes = $this->filterChanges($changes);
        if ($changes === []) {
            return;
        }

        $this->write($model, 'UPDATE', $this->filterChanges(array_intersect_key($original, $changes)), $changes, array_keys($changes));
    }

    public function recordDelete(Model $model): void
    {
        $values = $this->filterChanges($model->getAttributes());
        $this->write($model, 'DELETE', $values, [], array_keys($values));
    }

    public function recordCreate(Model $model): void
    {
        $values = $this->filterChanges($model->getAttributes());
        $this->write($model, 'CREATE', [], $values, array_keys($values));
    }

    public function recordApproval(MedicalRecordAddendum $addendum): void
    {
        $actor = auth()->user();
        if ($actor === null) {
            return;
        }

        AuditLog::forceCreate([
            'user_id' => $actor->getKey(),
            'user_name' => $actor->name,
            'action' => 'APPROVE',
            'module' => 'Medical Records',
            'record_type' => 'MedicalRecordAddendum',
            'record_id' => (string) $addendum->getKey(),
            'record_description' => 'Approved medical record correction addendum #'.$addendum->getKey().' for General Check-up #'.$addendum->medical_record_id.' and Patient #'.$addendum->patient_id,
            'changed_fields' => ['status', 'approved_by', 'approved_at'],
            'previous_values' => ['status' => 'pending'],
            'new_values' => [
                'status' => 'approved',
                'approved_by' => $addendum->approved_by,
                'approved_at' => $addendum->approved_at?->format(DATE_ATOM),
                'original_value' => $addendum->original_value,
                'corrected_value' => $addendum->corrected_value,
                'reason' => $addendum->content,
            ],
            'created_at' => now(),
        ]);
    }

    /** @param array<string, mixed> $previous @param array<string, mixed> $new @param array<int, string> $fields */
    private function write(Model $model, string $action, array $previous, array $new, array $fields): void
    {
        $actor = auth()->user();
        if ($actor === null || ! isset(self::MODULES[$model::class])) {
            return;
        }

        AuditLog::forceCreate([
            'user_id' => $actor->getKey(),
            'user_name' => $actor->name,
            'action' => $action,
            'module' => self::MODULES[$model::class],
            'record_type' => class_basename($model),
            'record_id' => $model->getKey() === null ? null : (string) $model->getKey(),
            'record_description' => $this->description($model),
            'changed_fields' => array_values($fields),
            'previous_values' => $previous,
            'new_values' => $new,
            'created_at' => now(),
        ]);
    }

    /** @param array<string, mixed> $values @return array<string, mixed> */
    private function filterChanges(array $values): array
    {
        return collect($values)
            ->reject(fn (mixed $value, string $field): bool => in_array($field, self::IGNORED_FIELDS, true))
            ->map(fn (mixed $value): mixed => $this->serializable($value))
            ->all();
    }

    private function serializable(mixed $value): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }
        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->serializable($item), $value);
        }
        if (is_object($value)) {
            return method_exists($value, 'toArray') ? $value->toArray() : (string) $value;
        }

        return $value;
    }

    private function description(Model $model): string
    {
        $id = (string) ($model->getKey() ?? 'new');
        $name = $this->displayName($model);

        return match ($model::class) {
            User::class => 'User #'.$id.($name !== '' ? ': '.$name : ''),
            PatientInformation::class => 'Patient #'.$id.($name !== '' ? ': '.$name : ''),
            Household::class => 'Family '.($model->family_number ?: '#'.$id),
            Queue::class => 'Queue #'.$id.' for Patient #'.$model->patient_id,
            VitalSign::class => 'Vital signs #'.$id.' for Patient #'.$model->patient_id,
            MedicalRecord::class => 'Medical record #'.$id.' for Patient #'.$model->patient_id,
            MedicalRecordAddendum::class => 'Medical record addendum #'.$id.' for General Check-up #'.$model->medical_record_id.' and Patient #'.$model->patient_id,
            FollowUp::class => 'Follow-up #'.$id.' for Patient #'.$model->patient_id,
            PatientProfile::class => 'Registration profile for Patient #'.$model->patient_id,
            Diagnosis::class => 'Diagnosis #'.$id.($name !== '' ? ': '.$name : ''),
            SyndromeCategory::class => 'Syndrome category #'.$id.($name !== '' ? ': '.$name : ''),
            SurveillanceSetting::class => 'Surveillance settings',
            default => class_basename($model).' #'.$id,
        };
    }

    private function displayName(Model $model): string
    {
        if (isset($model->name)) {
            return trim((string) $model->name);
        }

        if ($model instanceof PatientInformation) {
            return trim(implode(' ', array_filter([$model->first_name, $model->middle_name, $model->last_name])));
        }

        return '';
    }
}
