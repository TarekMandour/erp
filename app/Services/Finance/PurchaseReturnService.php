<?php

namespace App\Services\Finance;

use App\Models\Finance\AccountTree;
use App\Models\Finance\InventoryItem;
use App\Models\Finance\InventoryTransaction;
use App\Models\Finance\JournalEntry;
use App\Models\Finance\JournalEntryItem;
use App\Models\Finance\PostingScenario;
use App\Models\Finance\Product;
use App\Models\Finance\Purchase;
use App\Models\Finance\PurchaseReturn;
use App\Models\Finance\PurchaseReturnItem;
use App\Models\Finance\SupplierWallet;
use App\Models\Finance\WarehouseTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * مرتجع المشتريات: مستند مستقل يُرحَّل متزامناً داخل معاملة واحدة (فشل أي جزء يلغي الكل):
 *
 *  create() → حفظ المرتجع وبنوده + إخراج المخزون من مستودع الفاتورة بتكلفتها الأصلية
 *             + محفظة المورد (مدين بالإجمالي، ودائن بالمسترد فعلاً) + قيد purchase_return
 *             + قيد فرق التكلفة على 5012 إن لم يستوعبه متوسط التكلفة
 *  cancel() → إعادة المخزون + عكس القيود + حذف صفوف محفظته
 *
 * الفاتورة الأصلية لا تتغير.
 */
class PurchaseReturnService
{
    private const VARIANCE_ACCOUNT = '5012';

    public function __construct(
        private PurchaseReturnCalculator $calculator,
        private TransactionsService $transactions,
        private InventoryMovementService $inventory,
        private ManualJournalService $journal,
        private WalletBalanceService $balances,
        private InventoryAccounts $inventoryAccounts,
    ) {
    }

    /**
     * @param array $d  quantities (purchase_item_id => qty), date, paid?, notes?
     *
     * @throws ValidationException
     */
    public function create(Purchase $purchase, array $d): PurchaseReturn
    {
        return DB::transaction(function () use ($purchase, $d) {
            // قفل الفاتورة: مرتجعان متزامنان لا يتجاوزان معاً الكمية المتاحة
            $purchase = Purchase::whereKey($purchase->id)->lockForUpdate()->firstOrFail();

            $calc   = $this->calculator->calculate($purchase, $d['quantities'] ?? []);
            $header = $calc['header'];
            $ctx    = $this->calculator->context($purchase);

            $paid = array_key_exists('paid', $d) && $d['paid'] !== null && $d['paid'] !== ''
                ? round((float) $d['paid'], 2)
                : $this->calculator->defaultRefund($purchase, $header['total'], $ctx['prior']['paid']);

            if ($paid < 0 || $paid > $header['total'] + 0.001) {
                throw ValidationException::withMessages([
                    'paid' => 'المبلغ المسترد (' . number_format($paid, 2) . ') يجب ألا يتجاوز إجمالي المرتجع (' . number_format($header['total'], 2) . ').',
                ]);
            }

            $bankTypes = ['wallet', 'bank_online', 'bank_direct'];

            $return = PurchaseReturn::create($header + [
                'return_number'   => PurchaseReturn::generateNumber(),
                'purchase_id'     => $purchase->id,
                'supplier_id'     => $purchase->supplier_id,
                'warehouse_id'    => $purchase->warehouse_id,
                'date'            => $d['date'] ?? now()->toDateString(),
                'payment_type'    => $purchase->payment_type,
                'bank_account_id' => in_array($purchase->payment_type, $bankTypes, true) ? $purchase->bank_account_id : null,
                'status'          => 'confirmed',
                'is_full'         => $calc['is_full'],
                'notes'           => ($d['notes'] ?? null) ?: null,
                'paid'            => $paid,
                'created_by'      => auth('admin')->id(),
            ]);

            foreach ($calc['items'] as $line) {
                PurchaseReturnItem::create($line + ['purchase_return_id' => $return->id]);
            }

            $return->load('items.unitConversion', 'items.product:id,name', 'purchase');

            $this->assertScenario($return);

            $variance = 0.0;
            foreach ($return->items as $item) {
                $variance += $this->stockOut($return, $item);
            }
            $variance = round($variance, 2);
            $return->update(['cost_variance' => $variance]);

            $this->addWalletEntries($return);

            $this->transactions->process($return->fresh(['items', 'purchase']));
            $this->postVariance($return, $variance);

            return $return->fresh(['items', 'purchase']);
        });
    }

    /**
     * @throws ValidationException
     */
    public function cancel(PurchaseReturn $return, ?string $notes = null): PurchaseReturn
    {
        return DB::transaction(function () use ($return, $notes) {
            $return = PurchaseReturn::with('items.unitConversion')->whereKey($return->id)->lockForUpdate()->firstOrFail();

            if ($return->status === 'cancelled') {
                throw ValidationException::withMessages(['id' => 'هذا المرتجع ملغي بالفعل.']);
            }

            foreach ($return->items as $item) {
                $this->stockIn($return, $item);
            }

            $ids = JournalEntry::where('reference_type', PurchaseReturn::class)
                ->where('reference_id', $return->id)
                ->where('is_reversed', false)
                ->where('status', 'posted')
                ->orderBy('id')
                ->pluck('id');
            foreach ($ids as $id) {
                $this->transactions->reverseEntry(JournalEntry::with('items')->find($id), $return);
            }

            $this->removeWalletEntries($return);

            $return->update([
                'status' => 'cancelled',
                'notes'  => $notes ?: $return->notes,
            ]);

            return $return;
        });
    }

    // =========================================================================
    //  محفظة المورد: دائن = علينا للمورد، مدين = يخفض ما علينا (يطابق فاتورة الشراء)
    // =========================================================================

    private function addWalletEntries(PurchaseReturn $return): void
    {
        $base = [
            'supplier_id'        => $return->supplier_id,
            'purchase_id'        => null, // لا يُربط بالفاتورة: عكس الفاتورة يحذف صفوفه بهذا المعرف
            'purchase_return_id' => $return->id,
            'date'               => $return->date,
            'previous_balance'   => 0,
            'balance'            => 0,
        ];
        $label = 'مرتجع مشتريات رقم: ' . $return->return_number . ' (فاتورة ' . $return->purchase?->purchase_number . ')';

        if ((float) $return->total > 0) {
            SupplierWallet::create($base + ['description' => $label, 'debit' => $return->total, 'credit' => 0]);
        }
        if ((float) $return->paid > 0) {
            SupplierWallet::create($base + ['description' => 'المسترد من المورد عن مرتجع رقم: ' . $return->return_number, 'debit' => 0, 'credit' => $return->paid]);
        }

        $this->balances->recalculateSupplier($return->supplier_id);
    }

    private function removeWalletEntries(PurchaseReturn $return): void
    {
        SupplierWallet::where('purchase_return_id', $return->id)->delete();
        $this->balances->recalculateSupplier($return->supplier_id);
    }

    // =========================================================================
    //  المخزون والتكلفة
    // =========================================================================

    /**
     * إخراج الكمية من مستودع الفاتورة بتكلفتها الأصلية.
     *
     * @return float فرق التكلفة الذي لم يستوعبه المتوسط (موجب = أُخرج من حساب المخزون أكثر من قيمته المحسوبة)
     */
    private function stockOut(PurchaseReturn $return, PurchaseReturnItem $item): float
    {
        $product = Product::findOrFail($item->product_id);
        $qty     = $this->baseQuantity($item);
        $cost    = (float) $item->base_unit_cost;

        $inv       = $this->lockItem($return->warehouse_id, $item->product_id, $item->variant_id);
        $available = (float) $inv->quantity;

        if ($qty > $available + 0.000001) {
            throw ValidationException::withMessages([
                'items' => "المنتج «{$product->name}»: الكمية المتاحة في مستودع الفاتورة ({$this->fmt($available)}) أقل من الكمية المرتجعة ({$this->fmt($qty)}) بوحدة المخزون. إن كانت البضاعة في مستودع آخر فأعدها بتحويل مخزني أولاً.",
            ]);
        }

        $target = $this->inventory->costTarget($product, $item->variant_id);
        $total  = (float) InventoryItem::where('product_id', $item->product_id)
            ->when($item->variant_id, fn ($q) => $q->where('variant_id', $item->variant_id), fn ($q) => $q->whereNull('variant_id'))
            ->sum('quantity');
        $avg       = (float) ($target->average_cost ?? 0);
        $remaining = $total - $qty;

        // هل يستطيع المتوسط استيعاب الإخراج بتكلفة الفاتورة؟ (نفس شرط InventoryMovementService::costOut)
        $absorbed = $remaining > self::tolerance() && (($total * $avg) - ($qty * $cost)) / $remaining > 0;

        $removed  = $cost;
        $variance = 0.0;
        if ($absorbed) {
            $this->inventory->costOut($target, $item->product_id, $item->variant_id, $qty, $cost);
        } elseif ($avg > 0 && abs($cost - $avg) >= 0.01) {
            // فرق أقل من قرش للوحدة هو تقريب المتوسط (مخزَّن بخانتين) وليس فرق تكلفة
            // المتوسط يبقى كما هو: يخرج من التقييم بالمتوسط، والفرق عن تكلفة الفاتورة يُرحَّل على 5012
            $removed  = $avg;
            $variance = $qty * ($cost - $avg);
        }

        $item->update(['removed_unit_cost' => round($removed, 4)]);
        $inv->update(['quantity' => round($available - $qty, 3)]);

        $this->logMovement($return, $item, 'out', $qty, $cost, 'مرتجع مشتريات ' . $return->return_number);

        return $variance;
    }

    /** إعادة ما أُخرج عند إلغاء المرتجع، بنفس القيمة التي خرجت من التقييم */
    private function stockIn(PurchaseReturn $return, PurchaseReturnItem $item): void
    {
        $product = Product::findOrFail($item->product_id);
        $qty     = $this->baseQuantity($item);
        $removed = (float) $item->removed_unit_cost;

        $inv = $this->lockItem($return->warehouse_id, $item->product_id, $item->variant_id);

        if ($removed > 0) {
            $this->inventory->costIn($this->inventory->costTarget($product, $item->variant_id), $item->product_id, $item->variant_id, $qty, $removed);
        }
        $inv->update(['quantity' => round((float) $inv->quantity + $qty, 3)]);

        $this->logMovement($return, $item, 'in', $qty, (float) $item->base_unit_cost, 'إلغاء مرتجع مشتريات ' . $return->return_number);
    }

    /** تسوية حساب المخزون مع تقييمه الفعلي */
    private function postVariance(PurchaseReturn $return, float $variance): void
    {
        if (abs($variance) < 0.01) {
            return;
        }

        // حساب المستودع، وإلا نفس حساب المخزون الذي رحّل عليه قيد المرتجع
        $inventoryId = $this->inventoryAccounts->warehouseAccountId($return->warehouse_id)
            ?? JournalEntryItem::whereIn('account_tree_id', $this->inventoryAccounts->treeIds())
                ->whereHas('entry', fn ($q) => $q->where('reference_type', PurchaseReturn::class)->where('reference_id', $return->id))
                ->value('account_tree_id')
            ?? $this->inventoryAccounts->rootId();
        $varianceId  = AccountTree::where('code', self::VARIANCE_ACCOUNT)->value('id');
        if (! $inventoryId || ! $varianceId) {
            throw ValidationException::withMessages(['items' => 'حساب المخزون أو حساب فروقات المخزون (' . self::VARIANCE_ACCOUNT . ') غير موجود في شجرة الحسابات.']);
        }

        $amount      = abs($variance);
        $over        = $variance > 0; // القيد الأساسي أنقص المخزون أكثر من اللازم → نعيد الفرق إليه
        $description = 'فرق تكلفة مرتجع مشتريات ' . $return->return_number;

        $lines = [
            ['account_tree_id' => $inventoryId, 'debit' => $over ? $amount : 0, 'credit' => $over ? 0 : $amount, 'description' => $description],
            ['account_tree_id' => $varianceId,  'debit' => $over ? 0 : $amount, 'credit' => $over ? $amount : 0, 'description' => $description],
        ];
        $this->journal->validateLines($lines, true, 'items', [$inventoryId]);

        $entry = JournalEntry::create([
            'entry_number'   => $this->journal->nextEntryNumber(),
            'entry_type'     => 'inventory_adjustment',
            'date'           => $return->date,
            'description'    => $description,
            'reference_type' => PurchaseReturn::class,
            'reference_id'   => $return->id,
            'is_reversed'    => false,
            'created_by'     => auth('admin')->id(),
            'status'         => 'posted',
        ]);
        $this->journal->replaceItems($entry, $lines);
    }

    private function baseQuantity(PurchaseReturnItem $item): float
    {
        $rate = $item->unit_conversion_id ? (float) ($item->unitConversion?->conversion_rate ?: 1) : 1.0;

        return round((float) $item->quantity * ($rate > 0 ? $rate : 1), 3);
    }

    private static function tolerance(): float
    {
        return 0.0005;
    }

    private function lockItem(int $warehouseId, int $productId, ?int $variantId): InventoryItem
    {
        $inv = InventoryItem::where('warehouse_id', $warehouseId)
            ->where('product_id', $productId)
            ->when($variantId, fn ($q) => $q->where('variant_id', $variantId), fn ($q) => $q->whereNull('variant_id'))
            ->lockForUpdate()
            ->first();

        return $inv ?? InventoryItem::create(['warehouse_id' => $warehouseId, 'product_id' => $productId, 'variant_id' => $variantId, 'quantity' => 0]);
    }

    private function logMovement(PurchaseReturn $return, PurchaseReturnItem $item, string $type, float $qty, float $baseCost, string $notes): void
    {
        InventoryTransaction::create([
            'warehouse_id' => $return->warehouse_id,
            'product_id'   => $item->product_id,
            'variant_id'   => $item->variant_id,
            'type'         => $type,
            'quantity'     => $qty,
            'unit_cost'    => $baseCost,
            'notes'        => $notes,
            'created_by'   => auth('admin')->id(),
        ]);

        WarehouseTransaction::log([
            'warehouse_id'       => $return->warehouse_id,
            'product_id'         => $item->product_id,
            'variant_id'         => $item->variant_id,
            'unit_conversion_id' => null, // الكمية مسجلة بوحدة الأساس
            'type'               => $type,
            'quantity'           => $qty,
            'unit_cost'          => $baseCost,
            'reference_type'     => PurchaseReturn::class,
            'reference_id'       => $return->id,
            'notes'              => $notes,
            'created_by'         => auth('admin')->id(),
        ]);
    }

    // =========================================================================

    /** بدون سيناريو فعّال يُنشأ قيد احتياطي مسودة: نرفض بدلاً من ترك مرتجع بلا ترحيل */
    private function assertScenario(PurchaseReturn $return): void
    {
        $code = $return->getScenarioCode();

        if (! PostingScenario::where('code', $code)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages([
                'purchase_id' => "سيناريو الترحيل ({$code}) غير موجود أو غير مفعّل. فعّله من شاشة سيناريوهات الترحيل ثم أعد المحاولة.",
            ]);
        }
    }

    private function fmt(float $n): string
    {
        return rtrim(rtrim(number_format($n, 3, '.', ''), '0'), '.');
    }
}
