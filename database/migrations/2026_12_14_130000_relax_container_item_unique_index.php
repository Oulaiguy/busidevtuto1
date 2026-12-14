<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Les lignes d'articles sont supprimées « en douceur » (section 10) : l'unicité
 * article / conteneur est contrôlée à la validation, sur les lignes non supprimées.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('container_items', function (Blueprint $table) {
            $table->index('container_id');
            $table->dropUnique(['container_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::table('container_items', function (Blueprint $table) {
            $table->unique(['container_id', 'product_id']);
            $table->dropIndex(['container_id']);
        });
    }
};
