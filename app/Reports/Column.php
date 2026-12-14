<?php

namespace App\Reports;

/** Colonne d'un tableau de rapport ; le type fixe l'affichage et le format Excel. */
final class Column
{
    public const TEXT = 'text';

    public const INT = 'int';

    public const XOF = 'xof';

    public const MONEY = 'money';

    public const DEC4 = 'dec4';

    public const PERCENT = 'percent';

    public const RATE = 'rate';

    public const QTY = 'qty';

    public function __construct(
        public readonly string $label,
        public readonly string $type = self::TEXT,
    ) {}

    public function numeric(): bool
    {
        return $this->type !== self::TEXT;
    }
}
