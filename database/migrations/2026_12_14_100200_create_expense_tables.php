<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dépenses du conteneur et saisies de répartition (module 4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_categories', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name');
            $table->string('description')->nullable();
            $table->string('default_method', 30);
            $table->boolean('default_incorporable')->default(true);
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('container_id')->constrained()->cascadeOnDelete();
            $table->foreignId('expense_category_id')->constrained()->restrictOnDelete();
            $table->string('label');
            $table->decimal('amount', 18, 2)->comment("Montant dans la devise d'origine");
            $table->string('currency', 3)->default('XOF');
            $table->decimal('exchange_rate', 18, 6)->default(1);
            $table->date('exchange_rate_date')->nullable();
            $table->decimal('amount_xof', 18, 2)->comment('Arrondi au franc');
            $table->date('incurred_at')->nullable();
            $table->string('beneficiary')->nullable();
            $table->string('invoice_reference')->nullable();
            $table->boolean('is_incorporable')->default(true);
            $table->string('allocation_method', 30);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('expense_allocation_inputs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expense_id')->constrained()->cascadeOnDelete();
            // Imputation directe ou manuelle : une ligne par article concerné.
            $table->foreignId('container_item_id')->nullable()->constrained()->cascadeOnDelete();
            // Méthode combinée : une ligne par base pondérée.
            $table->string('basis', 30)->nullable();
            $table->decimal('value', 18, 4)->nullable()
                ->comment('Montant XOF (directe), pourcentage (manuelle) ou pondération en % (combinée)');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_allocation_inputs');
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('expense_categories');
    }
};
