<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * حساب المخزون الخاص بكل مستودع (اختياري).
 * بدونه تُرحَّل العمليات على حساب المخزون في سيناريو القيد، أو 1103 للعمليات التي لا سيناريو لها.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('warehouses', 'inventory_account_id')) {
            Schema::table('warehouses', function (Blueprint $table) {
                $table->foreignId('inventory_account_id')->nullable()->after('name')
                    ->constrained('account_trees')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('warehouses', 'inventory_account_id')) {
            Schema::table('warehouses', function (Blueprint $table) {
                $table->dropForeign(['inventory_account_id']);
                $table->dropColumn('inventory_account_id');
            });
        }
    }
};
