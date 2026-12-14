<?php

namespace App\Reports;

use App\Support\Format;
use Brick\Math\BigDecimal;

/** Mise en forme d'une valeur pour l'affichage (HTML, PDF, impression). */
final class CellFormatter
{
    public static function display(Column $column, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if (! $column->numeric() || ! is_numeric((string) $value)) {
            return (string) $value;
        }
        $value = BigDecimal::of((string) $value);

        return match ($column->type) {
            Column::XOF => Format::xof($value),
            Column::MONEY => Format::number($value, 2),
            Column::DEC4 => Format::number($value, 4),
            Column::PERCENT => Format::percent($value, 1),
            Column::RATE => Format::rate($value),
            default => Format::number($value),
        };
    }

    /** Format de nombre Excel de la colonne. */
    public static function excelFormat(Column $column): ?string
    {
        return match ($column->type) {
            Column::XOF => '#,##0" F"',
            Column::MONEY => '#,##0.00',
            Column::DEC4 => '#,##0.0000',
            Column::PERCENT => '0.0%',
            Column::RATE => '0.000###',
            Column::INT, Column::QTY => '#,##0',
            default => null,
        };
    }
}
