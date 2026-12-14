<?php

namespace App\Enums;

enum CalculationStatus: string
{
    case Draft = 'draft';
    case Validated = 'validated';
    case Superseded = 'superseded';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Brouillon',
            self::Validated => 'Validé',
            self::Superseded => 'Remplacé',
        };
    }
}
