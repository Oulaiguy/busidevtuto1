<?php

namespace App\Models;

use App\Enums\CalculationStatus;
use App\Models\Concerns\AuditsChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * Version d'un calcul de coût de revient. Une version validée est verrouillée (règle 14).
 */
class CostCalculation extends Model
{
    use AuditsChanges;

    protected $fillable = [
        'container_id', 'version', 'status', 'inputs_hash', 'inputs_snapshot',
        'total_purchase_xof', 'total_charges_xof', 'total_cost_xof',
        'calculated_by', 'validated_by', 'validated_at', 'reopen_reason',
    ];

    protected function casts(): array
    {
        return [
            'status' => CalculationStatus::class,
            'inputs_snapshot' => 'array',
            'total_purchase_xof' => 'decimal:2',
            'total_charges_xof' => 'decimal:2',
            'total_cost_xof' => 'decimal:2',
            'validated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Seul le passage « validé → remplacé » est permis sur une version validée.
        static::updating(function (CostCalculation $calculation) {
            if ($calculation->getOriginal('status') !== CalculationStatus::Validated) {
                return;
            }

            $dirty = array_values(array_diff(array_keys($calculation->getDirty()), ['updated_at']));
            $isSupersede = $calculation->status === CalculationStatus::Superseded
                && array_diff($dirty, ['status', 'reopen_reason']) === [];

            if (! $isSupersede) {
                throw new LogicException('Un calcul validé ne peut pas être modifié : créez une nouvelle version.');
            }
        });

        static::deleting(function (CostCalculation $calculation) {
            if ($calculation->status !== CalculationStatus::Draft) {
                throw new LogicException('Un calcul validé ou remplacé ne peut pas être supprimé.');
            }
        });
    }

    public function container(): BelongsTo
    {
        return $this->belongsTo(Container::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(ExpenseAllocation::class);
    }

    public function landedCosts(): HasMany
    {
        return $this->hasMany(LandedCost::class);
    }

    public function sellingPrices(): HasMany
    {
        return $this->hasMany(SellingPrice::class);
    }

    public function validator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by');
    }

    public function isLocked(): bool
    {
        return $this->status !== CalculationStatus::Draft;
    }
}
