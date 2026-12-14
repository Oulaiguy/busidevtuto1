<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_tasks', function (Blueprint $table) {
            $table->string('tool_use_id', 100)->nullable()->after('message_id');
            $table->json('preview')->nullable()->after('parameters')->comment('Aperçu montré avant confirmation');
        });
    }

    public function down(): void
    {
        Schema::table('agent_tasks', function (Blueprint $table) {
            $table->dropColumn(['tool_use_id', 'preview']);
        });
    }
};
