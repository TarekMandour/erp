<?php

namespace Tests\Feature\Finance;

use App\Models\Finance\AccountTree;
use App\Models\Finance\Customer;
use App\Models\Finance\InventoryItem;
use App\Models\Finance\InventoryTransfer;
use App\Models\Finance\JournalEntry;
use App\Models\Finance\Order;
use App\Models\Finance\PostingRule;
use App\Models\Finance\PostingScenario;
use App\Models\Finance\Product;
use App\Models\Finance\Purchase;
use App\Models\Finance\PurchaseReturn;
use App\Models\Finance\SalesReturn;
use App\Models\Finance\Supplier;
use App\Models\Finance\Treasury;
use App\Models\Finance\Warehouse;
use App\Models\Finance\WarehouseTransaction;
use Illuminate\Support\Facades\Cache;

/**
 * حساب المخزون لكل مستودع: حساب المستودع إن وُجد، وإلا حساب المخزون في سيناريو القيد (أو 1103).
 */
class WarehouseInventoryAccountTest extends FinanceTestCase
{
    private AccountTree $accA;
    private AccountTree $accB;
    private Warehouse $a;
    private Warehouse $b;
    private Warehouse $plain;
    private Product $pen;
    private Supplier $supplier;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        if (! \App\Models\Setting::find(1)) {
            \Illuminate\Support\Facades\DB::table('settings')->insert(['id' => 1]);
        }
        foreach (['purchase' => 'PURCHASE_CASH', 'purchase_return' => 'PURCHASE_RETURN_CASH', 'order' => 'ORDER_CASH', 'sales_return' => 'ORDER_RETURN_CASH'] as $type => $code) {
            PostingScenario::create(['code' => $code, 'name' => $code, 'operation_type' => $type, 'is_active' => 1, 'priority' => 10]);
        }
        AccountTree::firstOrCreate(['code' => '3001'], ['name' => 'رأس المال', 'type' => 'equity', 'account_type' => 'credit', 'level' => 1, 'is_active' => 1]);
        foreach ([
            '2026_11_18_000001_purchase_qa_batch1_fixes.php',
            '2026_11_18_000004_inventory_qa_batch4_fixes.php',
            '2026_11_18_000006_sales_qa_batch6_fixes.php',
            '2026_11_24_000001_create_sales_returns.php',
            '2026_11_29_000001_create_purchase_returns.php',
        ] as $migration) {
            $this->runMigrationUp($migration);
        }

        $this->accA  = $this->inventoryChild('11031', 'مخزن الإنتاج');
        $this->accB  = $this->inventoryChild('11032', 'مخزن المعرض');
        $this->a     = Warehouse::create(['name' => 'أ', 'is_active' => true, 'inventory_account_id' => $this->accA->id]);
        $this->b     = Warehouse::create(['name' => 'ب', 'is_active' => true, 'inventory_account_id' => $this->accB->id]);
        $this->plain = Warehouse::create(['name' => 'بلا حساب', 'is_active' => true]);
        $this->pen   = Product::create(['name' => 'قلم', 'sku' => 'PEN', 'is_active' => true, 'has_variants' => false]);

        Treasury::create(['name' => 'خزنة', 'account_tree_id' => $this->acc('1101')->id, 'currency' => 'SAR', 'balance' => 0, 'is_active' => true]);
        $this->supplier = Supplier::create(['company_name' => 'مورد', 'name' => 'مورد', 'account_status' => 'active']);
        $this->customer = Customer::create(['customer_code' => 'C1', 'name' => 'عميل', 'phone' => '0101', 'join_date' => '2026-01-01', 'account_status' => 'active']);
    }

    private function inventoryChild(string $code, string $name): AccountTree
    {
        $root = $this->acc('1103');

        return AccountTree::create(['code' => $code, 'name' => $name, 'parent_id' => $root->id, 'type' => 'asset',
            'account_type' => 'debit', 'level' => $root->level + 1, 'is_active' => true]);
    }

    private function purchase(Warehouse $wh): Purchase
    {
        $this->post(route('finance.purchases.store'), [
            'supplier_id' => $this->supplier->id, 'warehouse_id' => $wh->id, 'date' => now()->toDateString(),
            'payment_type' => 'cash', 'status' => 'received', 'paid' => 50,
            'items' => [['product_id' => $this->pen->id, 'variant_id' => '', 'quantity' => 10, 'unit_cost' => 5, 'discount' => 0, 'tax_rate' => 0]],
        ])->assertSessionHasNoErrors();

        return Purchase::latest('id')->firstOrFail();
    }

    private function order(Warehouse $wh): Order
    {
        $this->post(route('finance.orders.store'), [
            'customer_id' => $this->customer->id, 'warehouse_id' => $wh->id, 'date' => now()->toDateString(),
            'payment_type' => 'cash', 'status' => 'confirmed', 'shipping_cost' => 0, 'paid' => 40,
            'items' => [['product_id' => $this->pen->id, 'quantity' => 4, 'unit_price' => 10, 'unit_cost' => 0, 'discount' => 0, 'tax_rate' => 0]],
        ])->assertSessionHasNoErrors();

        return Order::latest('id')->firstOrFail();
    }

    private function move(Warehouse $wh, array $o = [], string $route = 'finance.inventory.store-adjust')
    {
        return $this->post(route($route), array_merge([
            'warehouse_id' => $wh->id, 'product_id' => $this->pen->id, 'type' => 'in', 'quantity' => 10,
            'unit_cost' => 5, 'counter_account_id' => $this->acc('3001')->id,
        ], $o));
    }

    private function transfer(Warehouse $from, Warehouse $to, float $qty = 4)
    {
        return $this->post(route('finance.inventory.transfers.store'), [
            'from_warehouse_id' => $from->id, 'to_warehouse_id' => $to->id, 'product_id' => $this->pen->id, 'quantity' => $qty,
        ]);
    }

    /** أرصدة 1103 وفرعيه [1103, أ, ب] */
    private function balances(): array
    {
        return [$this->ledger('1103'), $this->ledger('11031'), $this->ledger('11032')];
    }

    // ---------------------------------------------------------------- المستندات

    public function test_purchase_and_its_return_use_warehouse_account(): void
    {
        $purchase = $this->purchase($this->a);
        $this->assertEquals([0, 50, 0], $this->balances());

        $this->post(route('finance.purchase_returns.store'), [
            'purchase_id' => $purchase->id, 'date' => now()->toDateString(),
            'quantities' => [$purchase->items->first()->id => 4],
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, PurchaseReturn::count());
        $this->assertEquals([0, 30, 0], $this->balances());
    }

    public function test_sale_and_its_return_use_warehouse_account(): void
    {
        $this->purchase($this->a);
        $order = $this->order($this->a);
        $this->assertEquals([0, 30, 0], $this->balances());

        $this->post(route('finance.sales_returns.store'), [
            'order_id' => $order->id, 'date' => now()->toDateString(),
            'quantities' => [$order->items->first()->id => 1],
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, SalesReturn::count());
        $this->assertEquals([0, 35, 0], $this->balances());
    }

    public function test_warehouse_without_account_uses_scenario_account(): void
    {
        $this->purchase($this->plain);
        $this->assertEquals([50, 0, 0], $this->balances());

        // تغيير حساب المخزون في سيناريو الشراء يصبح هو البديل
        $general = $this->inventoryChild('11039', 'مخزون عام');
        PostingRule::where('debit_account_id', $this->acc('1103')->id)->update(['debit_account_id' => $general->id]);
        Cache::flush();

        $this->purchase($this->plain);
        $this->assertEquals(50, $this->ledger('11039'));

        // وحساب المستودع يتقدم على حساب السيناريو أيّاً كان
        $this->purchase($this->a);
        $this->assertEquals(50, $this->ledger('11039'));
        $this->assertEquals(50, $this->ledger('11031'));
    }

    /** متوسط التكلفة لم يستوعب سعر الفاتورة: فرق 5012 يُرحَّل على نفس حساب المخزون */
    public function test_purchase_return_variance_uses_same_inventory_account(): void
    {
        $purchase = $this->purchase($this->a);                                      // 10 @ 5
        $this->order($this->a);                                                     // خرج 4
        $this->move($this->b, ['quantity' => 1, 'unit_cost' => 1000])->assertSessionHasNoErrors();
        $this->move($this->a, ['quantity' => 4, 'unit_cost' => 0.01])->assertSessionHasNoErrors();
        $this->pen->update(['average_cost' => 1]);

        $this->post(route('finance.purchase_returns.store'), [
            'purchase_id' => $purchase->id, 'date' => now()->toDateString(),
            'quantities' => [$purchase->items->first()->id => 10],
        ])->assertSessionHasNoErrors();

        $return = PurchaseReturn::firstOrFail();
        $this->assertNotEquals(0, (float) $return->cost_variance);
        $this->assertSame(0, JournalEntry::where('reference_type', PurchaseReturn::class)
            ->whereHas('items', fn ($q) => $q->where('account_tree_id', $this->acc('1103')->id))->count());
        $this->assertEquals(0, $this->ledger('1103'));
    }

    // ---------------------------------------------------------------- التحويلات

    public function test_transfer_posts_entry_only_when_accounts_differ(): void
    {
        $this->move($this->a)->assertSessionHasNoErrors();                          // 10 @ 5

        $this->transfer($this->a, $this->b)->assertSessionHasNoErrors();
        $this->assertEquals([0, 30, 20], $this->balances());
        $this->assertSame(1, JournalEntry::where('reference_type', InventoryTransfer::class)->where('entry_type', 'inventory_transfer')->count());

        $this->transfer($this->b, $this->plain, 2)->assertSessionHasNoErrors();     // إلى بلا حساب = 1103
        $this->assertEquals([10, 30, 10], $this->balances());

        $same = Warehouse::create(['name' => 'ج', 'is_active' => true, 'inventory_account_id' => $this->accA->id]);
        $this->transfer($this->a, $same, 1)->assertSessionHasNoErrors();
        $this->assertEquals([10, 30, 10], $this->balances());
        $this->assertSame(2, JournalEntry::where('reference_type', InventoryTransfer::class)->count());
    }

    // ---------------------------------------------------------------- الحركة اليدوية

    public function test_manual_movement_screens_use_warehouse_account(): void
    {
        $this->move($this->a)->assertSessionHasNoErrors();
        $this->move($this->b, [], 'finance.warehouse-transactions.store')->assertSessionHasNoErrors();
        $this->move($this->plain)->assertSessionHasNoErrors();
        $this->assertEquals([50, 50, 50], $this->balances());
        $this->assertEquals(-150, $this->ledger('3001'));
    }

    public function test_counter_account_cannot_be_the_warehouse_own_account(): void
    {
        $this->move($this->a, ['counter_account_id' => $this->accA->id])->assertSessionHasErrors('counter_account_id');
        $this->move($this->plain, ['counter_account_id' => $this->acc('1103')->id])->assertSessionHasErrors('counter_account_id');
        $this->assertSame(0, WarehouseTransaction::count());

        // حساب مخزون آخر مسموح (مع تحذير في الشاشة)
        $this->move($this->a, ['counter_account_id' => $this->accB->id])->assertSessionHasNoErrors();
        $this->assertEquals([0, 50, -50], $this->balances());
    }

    public function test_movement_screens_list_inventory_sub_accounts(): void
    {
        foreach (['finance.inventory.adjust', 'finance.warehouse-transactions.create'] as $route) {
            $this->get(route($route))->assertOk()
                ->assertSee('11031 - مخزن الإنتاج')
                ->assertSee('11032 - مخزن المعرض')
                ->assertSee('inventory_account_label', false);
        }
        InventoryItem::create(['warehouse_id' => $this->a->id, 'product_id' => $this->pen->id, 'quantity' => 1]);
        $this->get(route('finance.inventory.adjust-item', InventoryItem::first()->id))->assertOk();
    }

    // ---------------------------------------------------------------- المستودع

    public function test_warehouse_account_selection_and_lock(): void
    {
        $this->get(route('finance.warehouses.create'))->assertOk()->assertSee('11031 - مخزن الإنتاج')->assertDontSee('3001 - ');

        foreach (['1103', '3001'] as $code) {
            $this->post(route('finance.warehouses.store'), ['name' => "w$code", 'inventory_account_id' => $this->acc($code)->id])
                ->assertSessionHasErrors('inventory_account_id');
        }
        $this->post(route('finance.warehouses.store'), ['name' => 'جديد', 'inventory_account_id' => $this->accA->id])->assertSessionHasNoErrors();
        $new = Warehouse::where('name', 'جديد')->firstOrFail();
        $this->assertSame($this->accA->id, (int) $new->inventory_account_id);

        // بلا حركات: التغيير مسموح
        $this->post(route('finance.warehouses.update'), ['id' => $new->id, 'name' => 'جديد', 'inventory_account_id' => ''])->assertSessionHasNoErrors();
        $this->assertNull($new->fresh()->inventory_account_id);

        $this->move($this->a)->assertSessionHasNoErrors();
        foreach (['', $this->accB->id] as $value) {
            $this->post(route('finance.warehouses.update'), ['id' => $this->a->id, 'name' => 'أ', 'inventory_account_id' => $value])
                ->assertSessionHasErrors('inventory_account_id');
        }
        // الحقل المقفل لا يُرسل: باقي البيانات تُحفظ والحساب يبقى
        $this->post(route('finance.warehouses.update'), ['id' => $this->a->id, 'name' => 'أ معدل'])->assertSessionHasNoErrors();
        $this->assertSame($this->accA->id, (int) $this->a->fresh()->inventory_account_id);
        $this->get(route('finance.warehouses.edit', $this->a->id))->assertOk()->assertSee('لا يمكن تغيير الحساب');
        $this->get(route('finance.warehouses.show', $this->a->id))->assertOk()->assertSee('11031 - مخزن الإنتاج');
    }

    public function test_account_linked_to_warehouse_cannot_be_deleted(): void
    {
        $this->post(route('finance.account_trees.delete'), ['id' => $this->accA->id])->assertStatus(422);
        $this->assertNotNull(AccountTree::find($this->accA->id));
    }
}
