<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * تعديل الطلب يحذف بنوده ويعيد إنشاءها، وبنود المرتجع الملغى تبقى كسجل.
 * المفتاح الأجنبي على order_item_id كان يمنع التعديل بعد إلغاء المرتجع.
 * (المرتجع المؤكد يقفل الطلب أصلاً، ومثله purchase_return_items.purchase_item_id بلا مفتاح)
 */
return new class extends Migration
{
    private const FK = 'sales_return_items_order_item_id_foreign';

    public function up(): void
    {
        if ($this->hasForeignKey()) {
            Schema::table('sales_return_items', fn (Blueprint $table) => $table->dropForeign(self::FK));
        }
    }

    public function down(): void
    {
        // لا يُعاد المفتاح إن وُجدت بنود مرتجعات ملغاة تشير إلى بنود طلب لم تعد موجودة
        $orphans = DB::table('sales_return_items')
            ->whereNotIn('order_item_id', DB::table('order_items')->select('id'))
            ->exists();

        if (! $this->hasForeignKey() && ! $orphans) {
            Schema::table('sales_return_items', fn (Blueprint $table) => $table->foreign('order_item_id', self::FK)->references('id')->on('order_items'));
        }
    }

    private function hasForeignKey(): bool
    {
        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'sales_return_items')
            ->where('CONSTRAINT_NAME', self::FK)
            ->exists();
    }
};
