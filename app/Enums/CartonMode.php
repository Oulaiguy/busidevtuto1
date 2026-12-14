<?php

namespace App\Enums;

enum CartonMode: string
{
    /** Nombre de cartons × pièces par carton. */
    case Uniform = 'uniform';
    /** Une ligne par carton. */
    case Variable = 'variable';

    public function label(): string
    {
        return match ($this) {
            self::Uniform => 'Quantité identique',
            self::Variable => 'Quantité variable',
        };
    }
}
