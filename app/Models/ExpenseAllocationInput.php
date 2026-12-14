<?php

namespace App\Models;

use App\Enums\AllocationMethod;
use App\Models\Concerns\AuditsChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExpenseAllocationInput extends Model
{
    use AuditsChanges;

    protected $fillable = ['expense_id', 'container_item_id', 'basis', 'value'];

    protected function casts(): array
    {
        return [
            'basis' => AllocationMethod::class,
            'value' => 'decimal:4',
        ];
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
