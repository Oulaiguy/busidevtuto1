<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Données de départ indispensables. Aucun utilisateur n'est créé ici :
 * le premier compte créé devient administrateur (section 3).
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            RolesAndPermissionsSeeder::class,
            ExpenseCategorySeeder::class,
            PricingTierSeeder::class,
            SettingsSeeder::class,
        ]);
    }
}
