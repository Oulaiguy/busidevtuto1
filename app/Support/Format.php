<?php

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Formats d'affichage français : « 3 780 000 F », « 1 579,4990 F ».
 */
final class Format
{
    private const THOUSANDS = "\u{202F}";

    public static function xof(BigDecimal|string|int|null $amount, int $decimals = 0): string
    {
        if ($amount === null) {
            return '—';
        }

        return self::number($amount, $decimals).self::THOUSANDS.'F';
    }

    public static function number(BigDecimal|string|int $value, int $decimals = 0): string
    {
        $value = BigDecimal::of($value)->toScale($decimals, RoundingMode::HalfUp);
        $negative = $value->isNegative();
        [$int, $dec] = array_pad(explode('.', (string) $value->abs()), 2, '');

        $int = preg_replace('/\B(?=(\d{3})+(?!\d))/', self::THOUSANDS, $int);

        return ($negative ? '−' : '').$int.($decimals > 0 ? ','.$dec : '');
    }

    /** Taux de change sans zéros inutiles : « 655,957 ». */
    public static function rate(BigDecimal|string $rate): string
    {
        $rate = BigDecimal::of($rate)->strippedOfTrailingZeros();

        return self::number($rate, max(0, $rate->getScale()));
    }

    public static function percent(BigDecimal|string $fraction, int $decimals = 0): string
    {
        return self::number(BigDecimal::of($fraction)->multipliedBy(100), $decimals).self::THOUSANDS.'%';
    }
}
