<?php

namespace App\Models;

use App\Models\Concerns\UsesUuidPrimaryKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SurgeryBooking extends Model
{
    use UsesUuidPrimaryKey;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'scheduled_at' => 'datetime',
            'preoperative_completed_at' => 'datetime',
            'surgery_started_at' => 'datetime',
            'postoperative_completed_at' => 'datetime',
            'follow_up_date' => 'date',
        ];
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class);
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function admission(): BelongsTo
    {
        return $this->belongsTo(Admission::class);
    }

    public function surgeon(): BelongsTo
    {
        return $this->belongsTo(User::class, 'surgeon_id');
    }

    public function booker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'booked_by');
    }

    public function preoperativeCompleter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'preoperative_completed_by');
    }

    public function postoperativeCompleter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'postoperative_completed_by');
    }

    public function surgeryStarter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'surgery_started_by');
    }
}
