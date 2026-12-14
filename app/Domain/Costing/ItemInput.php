<?php

namespace App\Domain\Costing;

use Brick\Math\BigDecimal;

/**
 * Une ligne d'article telle que le moteur la voit. Aucune dépendance à la base.
 */
final readonly class ItemInput
{
    /**
     * @param  int|string  $id  Identifiant de la ligne d'article (container_item)
     * @param  BigDecimal  $purchaseXof  Prix d'achat total en XOF (quantité commandée × prix × taux)
     * @param  int  $sellableQuantity  Reçue − endommagée
     * @param  int  $cartonCount  Nombre de cartons
     * @param  BigDecimal|null  $weight  Poids total de la ligne (kg), null si inconnu
     * @param  BigDecimal|null  $volume  Volume total de la ligne (m3), null si inconnu
     */
    public function __construct(
        public int|string $id,
        public string $label,
        public BigDecimal $purchaseXof,
        public int $sellableQuantity,
        public int $cartonCount,
        public ?BigDecimal $weight = null,
        public ?BigDecimal $volume = null,
    ) {}

    public static function make(
        int|string $id,
        string $label,
        string|int $purchaseXof,
        int $sellableQuantity,
        int $cartonCount,
        string|int|null $weight = null,
        string|int|null $volume = null,
    ): self {
        return new self(
            $id,
            $label,
            BigDecimal::of($purchaseXof),
            $sellableQuantity,
            $cartonCount,
            $weight === null ? null : BigDecimal::of($weight),
            $volume === null ? null : BigDecimal::of($volume),
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'purchase_xof' => (string) $this->purchaseXof,
            'sellable_quantity' => $this->sellableQuantity,
            'carton_count' => $this->cartonCount,
            'weight' => $this->weight === null ? null : (string) $this->weight,
            'volume' => $this->volume === null ? null : (string) $this->volume,
        ];
    }
}
