<?php

namespace Database\Seeders;

use App\Enums\AllocationMethod;
use App\Models\ExpenseCategory;
use Illuminate\Database\Seeder;

/**
 * Catégories de dépenses du module 4, avec leur méthode proposée par défaut.
 * Pas de catégorie « Achat » : le prix d'achat est saisi par article.
 */
class ExpenseCategorySeeder extends Seeder
{
    public function run(): void
    {
        $categories = [
            ['transport', 'Transport', 'Fret international', AllocationMethod::Volume],
            ['insurance', 'Assurance', 'Assurance des marchandises', AllocationMethod::PurchaseValue],
            ['customs', 'Douane', 'Droits et taxes douaniers', AllocationMethod::PurchaseValue],
            ['clearance', 'Dédouanement', 'Honoraires du transitaire', AllocationMethod::PurchaseValue],
            ['transit', 'Transit', 'Frais de transit', AllocationMethod::PurchaseValue],
            ['unloading', 'Déchargement', 'Déchargement du conteneur', AllocationMethod::CartonCount],
            ['handling', 'Manutention', 'Manipulation des marchandises', AllocationMethod::CartonCount],
            ['misc', 'Divers', 'Autres dépenses', AllocationMethod::PurchaseValue],
        ];

        foreach ($categories as $position => [$code, $name, $description, $method]) {
            ExpenseCategory::updateOrCreate(['code' => $code], [
                'name' => $name,
                'description' => $description,
                'default_method' => $method,
                'default_incorporable' => true,
                'position' => $position,
            ]);
        }
    }
}
