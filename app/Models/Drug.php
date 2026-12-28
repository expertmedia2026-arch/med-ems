<?php

namespace App\Models;

use App\Models\Concerns\UsesUuidPrimaryKey;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Drug extends Model
{
    use UsesUuidPrimaryKey;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:2',
            'is_active' => 'boolean',
            'is_fluid' => 'boolean',
        ];
    }

    protected function displayName(): Attribute
    {
        return Attribute::get(fn () => trim("{$this->name} {$this->strength} ({$this->form})"));
    }

    protected function isLowStock(): Attribute
    {
        return Attribute::get(fn () => $this->available_quantity <= $this->reorder_level);
    }

    protected function availableQuantity(): Attribute
    {
        return Attribute::get(fn () => max(0, (int) $this->stock_quantity - (int) $this->reserved_quantity));
    }

    public function scopeLowStock($query)
    {
        return $query->whereRaw('(stock_quantity - reserved_quantity) <= reorder_level');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(PrescriptionStockReservation::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(DrugStockMovement::class);
    }

    public function stockBatches(): HasMany
    {
        return $this->hasMany(DrugStockBatch::class);
    }

    public function emergencyStock(): HasOne
    {
        return $this->hasOne(EmergencyPharmacyStock::class);
    }
}
