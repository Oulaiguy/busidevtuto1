<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Versions de calcul, répartitions, coûts de revient et prix de vente
 * (modules 5 et 6). Une version validée n'est jamais modifiée.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cost_calculations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('container_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('status', 20)->default('draft')->comment('draft | validated | superseded');
            $table->char('inputs_hash', 64)->comment('Empreinte SHA-256 des entrées');
            $table->json('inputs_snapshot')->comment('Toutes les entrées, pour reproduire le calcul');
            $table->decimal('total_purchase_xof', 18, 2);
            $table->decimal('total_charges_xof', 18, 2);
            $table->decimal('total_cost_xof', 18, 2);
            $table->foreignId('calculated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('validated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('validated_at')->nullable();
            $table->text('reopen_reason')->nullable();
            $table->timestamps();

            $table->unique(['container_id', 'version']);
        });

        Schema::create('expense_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cost_calculation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('expense_id')->constrained()->restrictOnDelete();
            $table->foreignId('container_item_id')->constrained()->restrictOnDelete();
            $table->string('method', 30);
            $table->decimal('basis_value', 24, 6)->comment("Base de l'article pour cette méthode");
            $table->decimal('exact_share', 24, 6)->comment('Part exacte avant arrondi, en XOF');
            $table->decimal('amount_xof', 18, 2)->comment('Part arrondie au franc');
            $table->timestamps();
        });

        Schema::create('landed_costs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cost_calculation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('container_item_id')->constrained()->restrictOnDelete();
            $table->decimal('purchase_xof', 18, 2);
            $table->decimal('charges_xof', 18, 2);
            $table->decimal('total_cost_xof', 18, 2);
            $table->unsignedInteger('sellable_quantity');
            $table->decimal('unit_cost', 18, 4);
            $table->timestamps();

            $table->unique(['cost_calculation_id', 'container_item_id']);
        });

        Schema::create('pricing_tiers', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name');
            $table->string('threshold_unit', 20)->comment('carton | piece');
            $table->unsignedInteger('min_quantity')->default(1);
            $table->unsignedInteger('max_quantity')->nullable();
            $table->decimal('default_margin', 8, 4)->comment('Marge sur coût, en fraction (0.10 = 10 %)');
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('pricing_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pricing_tier_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_category_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->cascadeOnDelete();
            $table->decimal('margin', 8, 4);
            $table->timestamps();
        });

        Schema::create('selling_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cost_calculation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('container_item_id')->constrained()->restrictOnDelete();
            $table->foreignId('pricing_tier_id')->constrained()->restrictOnDelete();
            $table->decimal('margin', 8, 4);
            $table->decimal('theoretical_price', 18, 2);
            $table->decimal('rounded_price', 18, 2)->nullable();
            $table->unsignedInteger('rounding_step')->nullable();
            $table->boolean('below_cost_confirmed')->default(false);
            $table->timestamps();

            $table->unique(['cost_calculation_id', 'container_item_id', 'pricing_tier_id'], 'selling_prices_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('selling_prices');
        Schema::dropIfExists('pricing_rules');
        Schema::dropIfExists('pricing_tiers');
        Schema::dropIfExists('landed_costs');
        Schema::dropIfExists('expense_allocations');
        Schema::dropIfExists('cost_calculations');
    }
};
