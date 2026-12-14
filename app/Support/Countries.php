<?php

namespace App\Support;

use ResourceBundle;

/**
 * Liste des pays en français (données ICU de l'extension intl), indexée par code ISO 3166-1 alpha-2.
 */
final class Countries
{
    /** Codes ICU qui ne sont pas des pays. */
    private const EXCLUDED = ['EU', 'EZ', 'UN', 'QO', 'ZZ', 'XA', 'XB'];

    /** @var array<string, string>|null */
    private static ?array $cache = null;

    /** @return array<string, string> */
    public static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        $countries = [];
        foreach (ResourceBundle::create('fr', 'ICUDATA-region')->get('Countries') as $code => $name) {
            if (preg_match('/^[A-Z]{2}$/', (string) $code) && ! in_array($code, self::EXCLUDED, true)) {
                $countries[$code] = $name;
            }
        }

        $collator = new \Collator('fr_FR');
        uasort($countries, fn ($a, $b) => $collator->compare($a, $b));

        return self::$cache = $countries;
    }

    public static function name(?string $code): ?string
    {
        return $code === null ? null : (self::all()[$code] ?? $code);
    }

    /** @return list<string> */
    public static function codes(): array
    {
        return array_keys(self::all());
    }
}
