<?php

namespace Database\Seeders;

use App\Enums\AllocationMethod;
use App\Enums\CartonMode;
use App\Enums\ContainerStatus;
use App\Enums\Role;
use App\Models\Container;
use App\Models\ExpenseCategory;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Données de démonstration : le conteneur fictif de la section 8.
 * php artisan db:seed --class=DemoSeeder (jamais en production).
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Les données de démonstration ne doivent pas être chargées en production.');
        }

        $this->call(DatabaseSeeder::class);

        foreach (Role::cases() as $role) {
            User::firstOrCreate(['email' => "{$role->value}@aci.test"], [
                'name' => $role->label().' (démo)',
                'password' => 'password',
            ])->syncRoles([$role->value]);
        }

        $electricity = ProductCategory::firstOrCreate(['name' => 'Électricité']);
        $supplier = Supplier::firstOrCreate(['name' => 'Fournisseur de démonstration'], ['country' => 'CN']);

        $container = Container::firstOrCreate(['internal_reference' => 'DEMO-001'], [
            'number' => 'MSKU1234567',
            'supplier_id' => $supplier->id,
            'origin_country' => 'CN',
            'currency' => 'XOF',
            'exchange_rate' => '1',
            'status' => ContainerStatus::Received,
        ]);

        if ($container->items()->exists()) {
            return;
        }

        // Section 8.1 : articles.
        $lines = [
            ['LED-001', 'Ampoule LED', 1200, 1000, 1000, 0, [50, 20]],
            ['MPR-001', 'Multiprise', 1600, 400, 400, 10, [40, 10]],
            ['INT-001', 'Interrupteur', 500, 2000, 2000, 0, [40, 50]],
        ];

        foreach ($lines as $position => [$ref, $name, $price, $ordered, $received, $damaged, [$cartons, $perCarton]]) {
            $product = Product::firstOrCreate(['reference' => $ref], [
                'name' => $name,
                'product_category_id' => $electricity->id,
            ]);

            $container->items()->create([
                'product_id' => $product->id,
                'unit_price' => $price,
                'quantity_ordered' => $ordered,
                'quantity_received' => $received,
                'quantity_damaged' => $damaged,
                'carton_mode' => CartonMode::Uniform,
                'uniform_carton_count' => $cartons,
                'uniform_pieces_per_carton' => $perCarton,
                'position' => $position,
            ]);
        }

        // Section 8.1 : dépenses.
        $expenses = [
            ['customs', 'Droits de douane', 710_000, AllocationMethod::PurchaseValue],
            ['unloading', 'Déchargement', 130_000, AllocationMethod::CartonCount],
            ['misc', 'Frais divers', 100_000, AllocationMethod::PieceCount],
        ];

        foreach ($expenses as [$code, $label, $amount, $method]) {
            $container->expenses()->create([
                'expense_category_id' => ExpenseCategory::where('code', $code)->value('id'),
                'label' => $label,
                'amount' => $amount,
                'currency' => 'XOF',
                'exchange_rate' => '1',
                'is_incorporable' => true,
                'allocation_method' => $method,
            ]);
        }
    }
}
