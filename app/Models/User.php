<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'first_name', 'last_name', 'middle_name', 'username', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    use HasFactory, Notifiable;

    /** @var array<string, string> */
    public const ACCOUNT_TYPES = [
        'Staff' => 'Local Health Unit Staff',
        'Healthcare Personnel' => 'Doctor',
        'Admin' => 'Admin',
    ];

    public function hasAuthorizedRole(): bool
    {
        return in_array($this->role, self::ACCOUNT_TYPES, true);
    }

    protected static function booted(): void
    {
        static::saving(function (User $user): void {
            if ($user->exists && $user->isDirty('name') && ! $user->isDirty(['first_name', 'last_name', 'middle_name'])) {
                $user->first_name = null;
                $user->last_name = null;
                $user->middle_name = null;
            }
        });
    }

    protected $attributes = ['is_active' => true, 'professional_status' => 'unverified', 'professional_revision' => 0];

    protected $primaryKey = 'user_id';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'professional_revision' => 'integer',
            'professional_reviewed_at' => 'datetime',
        ];
    }

    public function medicalRecords(): HasMany
    {
        return $this->hasMany(MedicalRecord::class, 'handled_by', 'user_id');
    }

    public function fullName(): string
    {
        if (filled($this->first_name) && filled($this->last_name)) {
            return trim(implode(' ', array_filter([$this->first_name, $this->middle_name, $this->last_name])));
        }

        return trim($this->name ?? '');
    }

    public function recordedVitalSigns(): HasMany
    {
        return $this->hasMany(VitalSign::class, 'recorded_by', 'user_id');
    }

    public function professionalReviewer(): BelongsTo
    {
        return $this->belongsTo(self::class, 'professional_reviewed_by', 'user_id');
    }

    public function prescriptionName(): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $this->fullName()));
        if ($this->role !== 'Doctor' || $this->professional_status !== 'approved') {
            return $name;
        }

        $title = trim($this->professional_title ?? '');
        $credentials = trim($this->professional_credentials ?? '', " ,\t\n\r\0\x0B");
        if ($title !== '') {
            $name = preg_replace('/^(?:'.preg_quote($title, '/').'\s+)+/iu', '', $name);
        }
        if ($credentials !== '') {
            $credentialPatterns = array_map(fn (string $credential): string => preg_quote(trim($credential), '/'), explode(',', $credentials));
            $name = preg_replace('/(?:,?\s+(?:'.implode('|', $credentialPatterns).'))+$/iu', '', $name);
        }

        return trim(($title !== '' ? $title.' ' : '').trim($name, ' ,')).($credentials !== '' ? ', '.$credentials : '');
    }

    public function responsibleFollowUps(): HasMany
    {
        return $this->hasMany(FollowUp::class, 'responsible_doctor_id', 'user_id');
    }

    public function medicalRecordAddendums(): HasMany
    {
        return $this->hasMany(MedicalRecordAddendum::class, 'user_id', 'user_id');
    }
}
