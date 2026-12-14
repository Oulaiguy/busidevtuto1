<?php

namespace App\Enums;

/**
 * Méthodes de répartition des dépenses (module 5).
 */
enum AllocationMethod: string
{
    case PurchaseValue = 'purchase_value';
    case PieceCount = 'piece_count';
    case Weight = 'weight';
    case Volume = 'volume';
    case CartonCount = 'carton_count';
    case Direct = 'direct';
    case Manual = 'manual';
    case Combined = 'combined';

    public function label(): string
    {
        return match ($this) {
            self::PurchaseValue => "Valeur d'achat",
            self::PieceCount => 'Nombre de pièces',
            self::Weight => 'Poids',
            self::Volume => 'Volume',
            self::CartonCount => 'Nombre de cartons',
            self::Direct => 'Imputation directe',
            self::Manual => 'Manuelle',
            self::Combined => 'Combinée',
        };
    }

    /** Méthode calculée à partir d'une base de l'article (utilisable dans une combinaison). */
    public function isBasis(): bool
    {
        return in_array($this, [
            self::PurchaseValue, self::PieceCount, self::Weight, self::Volume, self::CartonCount,
        ], true);
    }
}
