<?php

namespace App\Models;

use App\Models\Concerns\UsesUuidPrimaryKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Department extends Model
{
    use UsesUuidPrimaryKey;

    public const FINANCE_NAME = 'Accounting & Finance';

    public const PHARMACY_NAME = 'Pharmacy';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['has_ward' => 'boolean'];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function headOfDepartment(): BelongsTo
    {
        return $this->belongsTo(User::class, 'hod_id');
    }

    public function consultationTypes(): HasMany
    {
        return $this->hasMany(ConsultationType::class);
    }

    public function services(): HasMany
    {
        return $this->hasMany(DepartmentService::class)->orderBy('name');
    }

    public function labTests(): HasMany
    {
        return $this->hasMany(LabTest::class);
    }

    public function inventoryItems(): HasMany
    {
        return $this->hasMany(DepartmentInventoryItem::class);
    }

    public function staffInvitations(): HasMany
    {
        return $this->hasMany(StaffInvitation::class);
    }

    public function admissions(): HasMany
    {
        return $this->hasMany(Admission::class);
    }

    public function isOphthalmology(): bool
    {
        return str_contains(strtolower($this->name), 'ophthalm');
    }
}
