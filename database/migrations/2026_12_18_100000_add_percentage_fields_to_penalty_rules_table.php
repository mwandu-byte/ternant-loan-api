<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A percentage rule needs to know what the % is taken from (each
     * business chooses) and may cap the result. Fixed rules leave both null.
     */
    public function up(): void
    {
        Schema::table('penalty_rules', function (Blueprint $table) {
            $table->string('penalty_base', 30)->nullable()->after('penalty_value');
            $table->decimal('max_penalty_amount', 15, 2)->nullable()->after('penalty_base');
        });
    }

    public function down(): void
    {
        Schema::table('penalty_rules', function (Blueprint $table) {
            $table->dropColumn(['penalty_base', 'max_penalty_amount']);
        });
    }
};
