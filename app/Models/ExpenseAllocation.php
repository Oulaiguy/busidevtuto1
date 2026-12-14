<?php

namespace App\Models;

use App\Enums\AllocationMethod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExpenseAllocation extends Model
{
    protected $fillable = [
        'cost_calculation_id', 'expense_id', 'container_item_id',
        'method', 'basis_value', 'exact_share', 'amount_xof',
    ];

    protected function casts(): array
    {
        return [
            'method' => AllocationMethod::class,
            'basis_value' => 'decimal:6',
            'exact_share' => 'decimal:6',
            'amount_xof' => 'decimal:2',
        ];
    }

    public function calculation(): BelongsTo
    {
        return $this->belongsTo(CostCalculation::class, 'cost_calculation_id');
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(ContainerItem::class, 'container_item_id');
    }
}
