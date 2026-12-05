<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PrescriptionMedication extends Model
{
    use HasFactory;

    public const FIELDS = [
        'name' => 'Medication name', 'strength' => 'Strength / concentration',
        'dosage' => 'Dosage', 'route' => 'Route of administration',
        'frequency' => 'Frequency', 'duration' => 'Duration',
        'quantity' => 'Quantity', 'instructions' => 'Special directions',
    ];

    protected $fillable = ['name', 'strength', 'dosage', 'route', 'frequency', 'duration', 'quantity', 'instructions'];

    public function prescription(): BelongsTo
    {
        return $this->belongsTo(Prescription::class);
    }
}
