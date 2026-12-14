<?php

namespace App\Models;

use App\Models\Concerns\AuditsChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SellingPrice extends Model
{
    use AuditsChanges;

    protected $fillable = [
        'cost_calculation_id', 'container_item_id', 'pricing_tier_id',
        'margin', 'theoretical_price', 'rounded_price', 'rounding_step', 'below_cost_confirmed',
    ];

    protected function casts(): array
    {
        return [
            'margin' => 'decimal:4',
            'theoretical_price' => 'decimal:2',
            'rounded_price' => 'decimal:2',
            'rounding_step' => 'integer',
            'below_cost_confirmed' => 'boolean',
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

    public function tier(): BelongsTo
    {
        return $this->belongsTo(PricingTier::class, 'pricing_tier_id');
    }
}
