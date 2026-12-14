<?php

namespace App\Support;

use Brick\Math\BigDecimal;

/**
 * Lecture des nombres saisis à la française : « 1 200,50 », « 655,957 », « 1.200,50 ».
 */
final class Numbers
{
    /**
     * Renvoie une chaîne décimale normalisée (« 1200.50 »), ou null si la saisie est vide.
     * Une saisie non numérique est renvoyée telle quelle pour que la validation la refuse.
     */
    public static function normalize(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            return self::fromFloat($value);
        }

        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        $clean = str_replace([' ', "\u{202F}", "\u{A0}", 'F', 'CFA', '€', '$'], '', $value);

        if (str_contains($clean, ',') && str_contains($clean, '.')) {
            // Le dernier séparateur est le séparateur décimal.
            $clean = strrpos($clean, ',') > strrpos($clean, '.')
                ? str_replace(['.', ','], ['', '.'], $clean)
                : str_replace(',', '', $clean);
        } else {
            $clean = str_replace(',', '.', $clean);
        }

        return is_numeric($clean) ? $clean : $value;
    }

    private static function fromFloat(int|float $value): string
    {
        if (is_int($value) || floor($value) === $value) {
            return (string) (int) $value;
        }

        // Une cellule Excel arrive en float : on garde 10 décimales significatives au plus.
        return rtrim(rtrim(number_format($value, 10, '.', ''), '0'), '.');
    }

    /**
     * « 15 » ou « 12,5 % » → fraction « 0.15 » / « 0.125 » ; null si vide ; false si illisible.
     */
    public static function percentToFraction(mixed $value): string|false|null
    {
        $clean = self::normalize(is_string($value) ? str_replace('%', '', $value) : $value);
        if ($clean === null) {
            return null;
        }
        if (! is_numeric($clean)) {
            return false;
        }

        return (string) BigDecimal::of($clean)->dividedBy(100, 6)->strippedOfTrailingZeros();
    }
}
