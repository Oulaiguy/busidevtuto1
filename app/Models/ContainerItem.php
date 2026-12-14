<?php

namespace App\Models;

use App\Enums\CartonMode;
use App\Models\Concerns\AuditsChanges;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Article dans un conteneur, avec ses quantités et ses cartons (module 3).
 */
class ContainerItem extends Model
{
    use AuditsChanges, HasFactory, SoftDeletes;

    protected $fillable = [
        'container_id', 'product_id', 'unit_price',
        'quantity_ordered', 'quantity_received', 'quantity_damaged',
        'unit_weight', 'total_weight', 'unit_volume', 'total_volume',
        'carton_mode', 'uniform_carton_count', 'uniform_pieces_per_carton', 'position',
    ];

    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:2',
            'quantity_ordered' => 'integer',
            'quantity_received' => 'integer',
            'quantity_damaged' => 'integer',
            'unit_weight' => 'decimal:4',
            'total_weight' => 'decimal:4',
            'unit_volume' => 'decimal:6',
            'total_volume' => 'decimal:6',
            'carton_mode' => CartonMode::class,
            'uniform_carton_count' => 'integer',
            'uniform_pieces_per_carton' => 'integer',
        ];
    }

    public function container(): BelongsTo
    {
        return $this->belongsTo(Container::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function cartons(): HasMany
    {
        return $this->hasMany(Carton::class)->orderBy('number');
    }

    /** Prix d'achat total en XOF : quantité commandée × prix unitaire × taux (règle 10). */
    public function purchaseXof(): BigDecimal
    {
        return BigDecimal::of($this->unit_price)
            ->multipliedBy($this->quantity_ordered)
            ->multipliedBy($this->container->exchange_rate)
            ->toScale(2, RoundingMode::HalfUp);
    }

    /** Quantité vendable = reçue − endommagée (règle 9). Avant réception, la quantité commandée. */
    public function sellableQuantity(): int
    {
        $received = $this->quantity_received ?? $this->quantity_ordered;

        return max(0, $received - (int) $this->quantity_damaged);
    }

    public function cartonCount(): int
    {
        return $this->carton_mode === CartonMode::Uniform
            ? (int) $this->uniform_carton_count
            : $this->cartons->count();
    }

    public function piecesInCartons(): int
    {
        return $this->carton_mode === CartonMode::Uniform
            ? (int) $this->uniform_carton_count * (int) $this->uniform_pieces_per_carton
            : (int) $this->cartons->sum('pieces');
    }

    /** Écart entre le total des cartons et la quantité reçue (0 si cohérent). */
    public function cartonDiscrepancy(): int
    {
        return $this->piecesInCartons() - ($this->quantity_received ?? $this->quantity_ordered);
    }

    /** Poids total de la ligne : total saisi, sinon unitaire × quantité reçue ; null si inconnu. */
    public function totalWeight(): ?BigDecimal
    {
        return $this->lineTotal($this->total_weight, $this->unit_weight);
    }

    public function totalVolume(): ?BigDecimal
    {
        return $this->lineTotal($this->total_volume, $this->unit_volume);
    }

    private function lineTotal(?string $total, ?string $unit): ?BigDecimal
    {
        if ($total !== null) {
            return BigDecimal::of($total);
        }
        if ($unit !== null) {
            return BigDecimal::of($unit)->multipliedBy($this->quantity_received ?? $this->quantity_ordered);
        }

        return null;
    }
}
