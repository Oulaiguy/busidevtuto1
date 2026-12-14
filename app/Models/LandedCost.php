<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LandedCost extends Model
{
    protected $fillable = [
        'cost_calculation_id', 'container_item_id',
        'purchase_xof', 'charges_xof', 'total_cost_xof', 'sellable_quantity', 'unit_cost',
    ];

    protected function casts(): array
    {
        return [
            'purchase_xof' => 'decimal:2',
            'charges_xof' => 'decimal:2',
            'total_cost_xof' => 'decimal:2',
            'sellable_quantity' => 'integer',
            'unit_cost' => 'decimal:4',
        ];
    }

    public function calculation(): BelongsTo
    {
        return $this->belongsTo(CostCalculation::class, 'cost_calculation_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(ContainerItem::class, 'container_item_id');
    }
}
