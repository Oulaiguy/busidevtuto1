<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Conteneurs, articles d'un conteneur et cartons (modules 2 et 3).
 *
 * Conventions (section 9.2) : montants DECIMAL(18,2), coûts unitaires
 * DECIMAL(18,4), taux de change DECIMAL(18,6). Jamais de FLOAT.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('containers', function (Blueprint $table) {
            $table->id();
            $table->string('number')->comment('Numéro du conteneur');
            $table->string('internal_reference')->unique();
            $table->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete();
            $table->string('origin_country', 2)->nullable();
            $table->date('ordered_at')->nullable();
            $table->date('arrived_at')->nullable();
            $table->date('received_at')->nullable();
            $table->string('currency', 3)->default('XOF')->comment('Devise de la facture fournisseur');
            $table->decimal('exchange_rate', 18, 6)->default(1)->comment('1 unité de devise = x XOF');
            $table->date('exchange_rate_date')->nullable();
            $table->string('status', 30)->default('preparing');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index('status');
        });

        Schema::create('container_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('container_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->decimal('unit_price', 18, 2)->comment("Prix d'achat unitaire dans la devise du conteneur");
            $table->unsignedInteger('quantity_ordered')->comment('Quantité commandée et facturée');
            $table->unsignedInteger('quantity_received')->nullable();
            $table->unsignedInteger('quantity_damaged')->default(0);
            $table->decimal('unit_weight', 18, 4)->nullable()->comment('kg par pièce');
            $table->decimal('total_weight', 18, 4)->nullable()->comment('kg pour la ligne, prioritaire sur unit_weight');
            $table->decimal('unit_volume', 18, 6)->nullable()->comment('m3 par pièce');
            $table->decimal('total_volume', 18, 6)->nullable()->comment('m3 pour la ligne, prioritaire sur unit_volume');
            $table->string('carton_mode', 20)->default('uniform')->comment('uniform | variable');
            $table->unsignedInteger('uniform_carton_count')->nullable();
            $table->unsignedInteger('uniform_pieces_per_carton')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['container_id', 'product_id']);
        });

        Schema::create('cartons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('container_item_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->unsignedInteger('pieces');
            $table->timestamps();

            $table->unique(['container_item_id', 'number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cartons');
        Schema::dropIfExists('container_items');
        Schema::dropIfExists('containers');
    }
};
