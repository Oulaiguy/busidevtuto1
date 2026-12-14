<?php

namespace Database\Seeders;

use App\Models\PricingTier;
use Illuminate\Database\Seeder;

/**
 * Niveaux de clientèle du module 6 (seuils et marges indicatifs, modifiables).
 */
class PricingTierSeeder extends Seeder
{
    public function run(): void
    {
        $tiers = [
            ['wholesale', 'Grossiste', 'carton', 10, null, '0.1000'],
            ['semi_wholesale', 'Semi-grossiste', 'carton', 1, 9, '0.1500'],
            ['retail', 'Détaillant', 'piece', 1, null, '0.2500'],
        ];

        foreach ($tiers as $position => [$code, $name, $unit, $min, $max, $margin]) {
            PricingTier::firstOrCreate(['code' => $code], [
                'name' => $name,
                'threshold_unit' => $unit,
                'min_quantity' => $min,
                'max_quantity' => $max,
                'default_margin' => $margin,
                'position' => $position,
            ]);
        }
    }
}
