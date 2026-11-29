<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * مرتجعات المشتريات: مستند مستقل يُنشأ من فاتورة شراء مستلمة.
 *
 *  - purchase_returns / purchase_return_items
 *  - supplier_wallets.purchase_return_id: صفوف المحفظة تُربط بالمرتجع (وليس purchase_id)
 *    حتى لا يحذفها عكس الفاتورة الأصلية
 *  - قواعد PURCHASE_RETURN_* موحّدة: مدين حساب الدفع بالمسترد فعلاً + مدين الموردين بالباقي،
 *    دائن المخزون (صافي) + دائن الضريبة، ثم تفعيل السيناريوهات
 */
return new class extends Migration
{
    /** كود السيناريو => كود حساب الدفع (الجزء المسترد) */
    private array $paymentAccounts = [
        'PURCHASE_RETURN_CASH'         => '1101',
        'PURCHASE_RETURN_CREDIT'       => '1101',
        'PURCHASE_RETURN_INSTALLMENTS' => '1101',
        'PURCHASE_RETURN_WALLET'       => '1106',
        'PURCHASE_RETURN_BANK_ONLINE'  => '1107',
        'PURCHASE_RETURN_BANK_DIRECT'  => '1108',
        'PURCHASE_RETURN_CHECK'        => '2105',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('purchase_returns')) {
            Schema::create('purchase_returns', function (Blueprint $table) {
                $table->id();
                $table->string('return_number', 50)->unique();
                $table->foreignId('purchase_id')->constrained('purchases');
                $table->foreignId('supplier_id')->constrained('suppliers');
                $table->foreignId('warehouse_id')->constrained('warehouses');
                $table->date('date');
                $table->enum('payment_type', ['cash', 'credit', 'installments', 'wallet', 'bank_online', 'bank_direct', 'check'])->default('cash');
                $table->foreignId('bank_account_id')->nullable()->constrained('bank_accounts')->nullOnDelete();
                $table->enum('status', ['confirmed', 'cancelled'])->default('confirmed');
                $table->boolean('is_full')->default(false)->comment('يكمل إرجاع كل كميات الفاتورة');
                $table->text('notes')->nullable();
                $table->decimal('subtotal', 12, 2)->default(0);
                $table->decimal('discount', 12, 2)->default(0);
                $table->decimal('tax', 12, 2)->default(0);
                $table->decimal('total', 12, 2)->default(0);
                $table->decimal('paid', 12, 2)->default(0)->comment('المسترد من المورد فعلاً');
                $table->decimal('cost_variance', 12, 2)->default(0)->comment('فرق تكلفة لم يستوعبه المتوسط (5012)');
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('purchase_return_items')) {
            Schema::create('purchase_return_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('purchase_return_id')->constrained('purchase_returns')->cascadeOnDelete();
                // بلا قيد أجنبي: تعديل الفاتورة (بعد إلغاء مرتجعاتها) يعيد إنشاء بنودها
                $table->unsignedBigInteger('purchase_item_id')->index();
                $table->foreignId('product_id')->constrained('products');
                $table->foreignId('variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
                $table->foreignId('unit_conversion_id')->nullable()->constrained('unit_conversions')->nullOnDelete();
                $table->decimal('quantity', 12, 3);
                $table->decimal('unit_cost', 12, 2);
                $table->decimal('base_unit_cost', 12, 4)->default(0)->comment('تكلفة وحدة الأساس من الفاتورة');
                $table->decimal('removed_unit_cost', 12, 4)->default(0)->comment('القيمة التي خرجت فعلاً من تقييم المخزون لكل وحدة أساس');
                $table->decimal('gross', 12, 2)->default(0);
                $table->decimal('discount', 12, 2)->default(0);
                $table->decimal('subtotal', 12, 2)->default(0);
                $table->decimal('tax_rate', 5, 2)->default(0);
                $table->decimal('tax', 12, 2)->default(0);
                $table->decimal('total', 12, 2)->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('supplier_wallets', 'purchase_return_id')) {
            Schema::table('supplier_wallets', function (Blueprint $table) {
                $table->unsignedBigInteger('purchase_return_id')->nullable()->after('purchase_id')->index();
            });
        }

        $this->rewriteRules();
    }

    public function down(): void
    {
        DB::table('posting_scenarios')->where('code', 'like', 'PURCHASE_RETURN_%')->update(['is_active' => 0]);

        if (Schema::hasColumn('supplier_wallets', 'purchase_return_id')) {
            Schema::table('supplier_wallets', fn (Blueprint $table) => $table->dropColumn('purchase_return_id'));
        }
        Schema::dropIfExists('purchase_return_items');
        Schema::dropIfExists('purchase_returns');
    }

    /** البيانات تُعدَّل فقط إذا كانت الشجرة والسيناريوهات مبذورة (التثبيت الجديد يأخذها من الـ seeders) */
    private function rewriteRules(): void
    {
        $acc = fn (string $code) => DB::table('account_trees')->where('code', $code)->value('id');

        $inventory = $acc('1103');
        $vat       = $acc('2102');
        $suppliers = $acc('2101');

        foreach ($this->paymentAccounts as $code => $payCode) {
            $scenarioId = DB::table('posting_scenarios')->where('code', $code)->value('id');
            $payId      = $acc($payCode);
            if (! $scenarioId || ! $inventory || ! $vat || ! $suppliers || ! $payId) {
                continue;
            }

            DB::table('posting_rules')->where('scenario_id', $scenarioId)->delete();
            DB::table('posting_rules')->insert([
                $this->rule($scenarioId, 1, $payId, null, 'total', 'paid'),
                $this->rule($scenarioId, 2, $suppliers, null, 'formula', null, 'total - paid'),
                $this->rule($scenarioId, 3, null, $inventory, 'subtotal', 'subtotal'),
                $this->rule($scenarioId, 4, null, $vat, 'tax', 'tax'),
            ]);

            DB::table('posting_scenarios')->where('id', $scenarioId)->update(['is_active' => 1]);

            Cache::forget("posting_rules:{$scenarioId}");
            Cache::forget("posting_scenario:{$code}");
        }
    }

    private function rule(int $scenarioId, int $sort, ?int $debit, ?int $credit, string $type, ?string $field, ?string $formula = null): array
    {
        return [
            'scenario_id'       => $scenarioId,
            'rule_group'        => 1,
            'debit_account_id'  => $debit,
            'credit_account_id' => $credit,
            'amount_type'       => $type,
            'amount_field'      => $field,
            'formula'           => $formula,
            'is_required'       => 1,
            'sort_order'        => $sort,
            'created_at'        => now(),
            'updated_at'        => now(),
        ];
    }
};
