<?php

namespace App\Models;

use App\Models\Concerns\UsesUuidPrimaryKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Hospital extends Model
{
    use UsesUuidPrimaryKey;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'offline_enabled' => 'boolean',
        ];
    }

    public function isStandalonePharmacy(): bool
    {
        return $this->facility_type === 'standalone_pharmacy';
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function settings(): HasMany
    {
        return $this->hasMany(HospitalSetting::class);
    }

    public function paymentAccount(): HasOne
    {
        return $this->hasOne(HospitalPaymentAccount::class);
    }

    public function modules(): HasMany
    {
        return $this->hasMany(HospitalModule::class);
    }

    public function workflows(): HasMany
    {
        return $this->hasMany(HospitalWorkflow::class);
    }

    public function hasModule(string $key): bool
    {
        return (bool) $this->modules()->where('module', $key)->value('enabled');
    }
}
