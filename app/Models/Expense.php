<?php

namespace App\Models;

use App\Enums\AllocationMethod;
use App\Models\Concerns\AuditsChanges;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Dépense d'un conteneur (module 4). Le prix d'achat n'en est jamais une (règle 4).
 */
class Expense extends Model
{
    use AuditsChanges, HasFactory, SoftDeletes;

    protected $fillable = [
        'container_id', 'expense_category_id', 'label',
        'amount', 'currency', 'exchange_rate', 'exchange_rate_date', 'amount_xof',
        'incurred_at', 'beneficiary', 'invoice_reference',
        'is_incorporable', 'allocation_method', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'exchange_rate' => 'decimal:6',
            'exchange_rate_date' => 'date',
            'amount_xof' => 'decimal:2',
            'incurred_at' => 'date',
            'is_incorporable' => 'boolean',
            'allocation_method' => AllocationMethod::class,
        ];
    }

    protected static function booted(): void
    {
        // Le montant XOF est toujours recalculé : montant d'origine × taux, arrondi au franc (règle 8).
        static::saving(function (Expense $expense) {
            $expense->amount_xof = (string) self::toXof($expense->amount, $expense->exchange_rate ?? 1);
        });
    }

    public static function toXof(string|int $amount, string|int $rate): BigDecimal
    {
        return BigDecimal::of($amount)->multipliedBy($rate)->toScale(0, RoundingMode::HalfUp)->toScale(2);
    }

    public function container(): BelongsTo
    {
        return $this->belongsTo(Container::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }

    public function allocationInputs(): HasMany
    {
        return $this->hasMany(ExpenseAllocationInput::class);
    }

    /** Justificatifs (facture, reçu…). */
    public function documents(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }
}
