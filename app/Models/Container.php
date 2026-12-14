<?php

namespace App\Models;

use App\Enums\CalculationStatus;
use App\Enums\ContainerStatus;
use App\Models\Concerns\AuditsChanges;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Container extends Model
{
    use AuditsChanges, HasFactory, SoftDeletes;

    protected $fillable = [
        'number', 'internal_reference', 'supplier_id', 'origin_country',
        'ordered_at', 'arrived_at', 'received_at',
        'currency', 'exchange_rate', 'exchange_rate_date',
        'status', 'status_before_archive', 'notes', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'ordered_at' => 'date',
            'arrived_at' => 'date',
            'received_at' => 'date',
            'exchange_rate_date' => 'date',
            'exchange_rate' => 'decimal:6',
            'status' => ContainerStatus::class,
            'status_before_archive' => ContainerStatus::class,
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ContainerItem::class)->orderBy('position')->orderBy('id');
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    public function calculations(): HasMany
    {
        return $this->hasMany(CostCalculation::class)->orderBy('version');
    }

    public function validatedCalculation(): HasOne
    {
        return $this->hasOne(CostCalculation::class)->where('status', CalculationStatus::Validated);
    }

    public function isEditable(): bool
    {
        return $this->status->isEditable();
    }
}
