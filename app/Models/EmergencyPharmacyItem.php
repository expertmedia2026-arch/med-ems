<?php

namespace App\Models;

use App\Models\Concerns\UsesUuidPrimaryKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EmergencyPharmacyItem extends Model
{
    use UsesUuidPrimaryKey;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['unit_price' => 'decimal:2', 'is_active' => 'boolean'];
    }

    public function uses(): HasMany
    {
        return $this->hasMany(EmergencyItemUse::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(EmergencyPharmacyItemMovement::class);
    }
}
