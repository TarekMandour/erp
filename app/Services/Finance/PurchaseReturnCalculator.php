<?php

namespace App\Services\Finance;

use App\Helpers\Helper;
use App\Models\Finance\Purchase;
use App\Models\Finance\PurchaseReturn;
use App\Models\Finance\PurchaseReturnItem;
use Illuminate\Validation\ValidationException;

/**
 * حساب مرتجع المشتريات من أرقام الفاتورة الأصلية:
 *
 *  - قيمة البند المرتجع = صافيه بعد خصمه مع ضريبته بنسبة الكمية
 *  - آخر كمية متبقية من البند تأخذ باقي قيمته (فروق التقريب لا تتراكم)
 *  - المرتجع الذي يكمل الفاتورة يطابق مجموع المرتجعات معه إجماليات الفاتورة بالضبط
 *  - وضع التسعير (شامل/غير شامل) يُستنتج من بنود الفاتورة نفسها لا من الإعداد الحالي
 */
class PurchaseReturnCalculator
{
    private const EPS = 0.0005;

    /**
     * حالة كل بند: المشترى/المرتجع سابقاً/المتاح + قيمه الكاملة
     *
     * @return array{inclusive: bool, rows: array<int, array>, prior: array<string, float>, has_prior: bool}
     */
    public function context(Purchase $purchase): array
    {
        $purchase->loadMissing('items.product:id,name,sku,unit_id', 'items.variant:id,product_id,sku', 'items.unitConversion');

        $inclusive = $this->detectInclusive($purchase);

        $prior = PurchaseReturnItem::query()
            ->join('purchase_returns', 'purchase_returns.id', '=', 'purchase_return_items.purchase_return_id')
            ->where('purchase_returns.purchase_id', $purchase->id)
            ->where('purchase_returns.status', 'confirmed')
            ->selectRaw('purchase_return_items.purchase_item_id, SUM(purchase_return_items.quantity) q, SUM(purchase_return_items.gross) g, SUM(purchase_return_items.discount) d, SUM(purchase_return_items.subtotal) s, SUM(purchase_return_items.tax) t, SUM(purchase_return_items.total) tot')
            ->groupBy('purchase_return_items.purchase_item_id')
            ->get()->keyBy('purchase_item_id');

        $rows = [];
        foreach ($purchase->items as $item) {
            $qty   = (float) $item->quantity;
            $gross = round($qty * (float) $item->unit_cost, 2);
            $disc  = round((float) $item->discount, 2);
            $net   = $qty * (float) $item->unit_cost - (float) $item->discount;
            $rate  = (float) $item->tax_rate;
            $tax   = $this->lineTax($net, $rate, $inclusive);
            $total = $inclusive ? round($net, 2) : round(round($net, 2) + $tax, 2);
            $p     = $prior->get($item->id);

            $baseQty = $this->baseQuantity($item, $qty);

            $rows[$item->id] = [
                'item'      => $item,
                'bought'    => $qty,
                'returned'  => (float) ($p->q ?? 0),
                'remaining' => round($qty - (float) ($p->q ?? 0), 3),
                // تكلفة وحدة الأساس بدون ضريبة (نفس PurchaseService::baseUnitCost)
                'base_cost' => $baseQty > 0 ? max(0.0, ($inclusive && $rate > 0 ? $net * 100 / (100 + $rate) : $net) / $baseQty) : 0.0,
                'full'      => ['gross' => $gross, 'discount' => $disc, 'subtotal' => round($total - $tax, 2), 'tax' => $tax, 'total' => $total],
                'prior'     => ['gross' => (float) ($p->g ?? 0), 'discount' => (float) ($p->d ?? 0), 'subtotal' => (float) ($p->s ?? 0), 'tax' => (float) ($p->t ?? 0), 'total' => (float) ($p->tot ?? 0)],
            ];
        }

        $confirmed = PurchaseReturn::where('purchase_id', $purchase->id)->where('status', 'confirmed');

        return [
            'inclusive' => $inclusive,
            'rows'      => $rows,
            'prior'     => [
                'subtotal' => round((float) (clone $confirmed)->sum('subtotal'), 2),
                'tax'      => round((float) (clone $confirmed)->sum('tax'), 2),
                'total'    => round((float) (clone $confirmed)->sum('total'), 2),
                'paid'     => round((float) (clone $confirmed)->sum('paid'), 2),
            ],
            'has_prior' => (clone $confirmed)->exists(),
        ];
    }

    /**
     * @param  array<int|string, float|string>  $quantities  purchase_item_id => الكمية المرتجعة (بوحدة البند)
     * @return array{items: array<int, array>, header: array<string, float>, is_full: bool, inclusive: bool}
     *
     * @throws ValidationException
     */
    public function calculate(Purchase $purchase, array $quantities): array
    {
        if ($purchase->status !== 'received') {
            throw ValidationException::withMessages(['purchase_id' => 'لا يمكن إنشاء مرتجع لفاتورة بهذه الحالة (' . $purchase->status_label . ').']);
        }

        $ctx = $this->context($purchase);

        $items = [];
        foreach ($quantities as $itemId => $qty) {
            $qty = round((float) $qty, 3);
            if ($qty <= 0) {
                continue;
            }

            $row = $ctx['rows'][(int) $itemId] ?? null;
            if (! $row) {
                throw ValidationException::withMessages(['items' => 'بند غير تابع لهذه الفاتورة.']);
            }

            $name = $row['item']->product?->name ?? ('#' . $row['item']->product_id);
            if ($qty > $row['remaining'] + self::EPS) {
                throw ValidationException::withMessages([
                    'items' => "المنتج «{$name}»: الكمية المرتجعة ({$this->fmt($qty)}) أكبر من المتاح للإرجاع ({$this->fmt($row['remaining'])}).",
                ]);
            }

            $items[(int) $itemId] = $this->line($row, $qty, $ctx['inclusive']);
        }

        if (! $items) {
            throw ValidationException::withMessages(['items' => 'حدّد كمية مرتجعة لبند واحد على الأقل.']);
        }

        $isFull = true;
        foreach ($ctx['rows'] as $id => $row) {
            if ($row['remaining'] - (float) ($items[$id]['quantity'] ?? 0) > self::EPS) {
                $isFull = false;
                break;
            }
        }

        $items    = array_values($items);
        $subtotal = round(array_sum(array_column($items, 'subtotal')), 2);
        $tax      = round(array_sum(array_column($items, 'tax')), 2);
        $total    = round(array_sum(array_column($items, 'total')), 2);

        if ($isFull) {
            // يكمل الفاتورة: الإجماليات = إجماليات الفاتورة − ما سبق إرجاعه، والفرق (قرش تقريب) على آخر بند
            $subtotal2 = round((float) $purchase->subtotal - $ctx['prior']['subtotal'], 2);
            $tax2      = round((float) $purchase->tax - $ctx['prior']['tax'], 2);
            $total2    = round((float) $purchase->total - $ctx['prior']['total'], 2);

            $last = count($items) - 1;
            $items[$last]['subtotal'] = round($items[$last]['subtotal'] + $subtotal2 - $subtotal, 2);
            $items[$last]['tax']      = round($items[$last]['tax'] + $tax2 - $tax, 2);
            $items[$last]['total']    = round($items[$last]['total'] + $total2 - $total, 2);

            [$subtotal, $tax, $total] = [$subtotal2, $tax2, $total2];
        }

        return [
            'items'     => $items,
            'is_full'   => $isFull,
            'inclusive' => $ctx['inclusive'],
            'header'    => [
                'subtotal' => $subtotal,
                'discount' => round(array_sum(array_column($items, 'discount')), 2),
                'tax'      => $tax,
                'total'    => $total,
            ],
        ];
    }

    /**
     * المبلغ الافتراضي المسترد من المورد: الدفع الفوري (نقدي/محفظة/بنك) حتى حد ما دفعناه فعلاً،
     * والآجل/الأقساط/الشيك صفر (يخفض ما علينا للمورد في محفظته)
     */
    public function defaultRefund(Purchase $purchase, float $total, float $priorPaid): float
    {
        if (! in_array($purchase->payment_type, ['cash', 'wallet', 'bank_online', 'bank_direct'], true)) {
            return 0.0;
        }

        return round(max(0.0, min($total, (float) $purchase->paid - $priorPaid)), 2);
    }

    // -------------------------------------------------------------------------

    private function line(array $row, float $qty, bool $inclusive): array
    {
        $item  = $row['item'];
        $full  = $row['full'];
        $prior = $row['prior'];
        $rate  = (float) $item->tax_rate;

        if (abs($qty - $row['remaining']) <= self::EPS) {
            // آخر ما تبقى من البند: يأخذ باقي قيمته
            $values = [];
            foreach (['gross', 'discount', 'subtotal', 'tax', 'total'] as $key) {
                $values[$key] = round($full[$key] - $prior[$key], 2);
            }
        } else {
            $share = $qty / (float) $row['bought'];
            $gross = round($qty * (float) $item->unit_cost, 2);
            $disc  = min($gross, round($full['discount'] * $share, 2));
            $net   = round($gross - $disc, 2);
            $tax   = $this->lineTax($net, $rate, $inclusive);
            $total = $inclusive ? $net : round($net + $tax, 2);

            $values = ['gross' => $gross, 'discount' => $disc, 'subtotal' => round($total - $tax, 2), 'tax' => $tax, 'total' => $total];
        }

        return [
            'purchase_item_id'   => $item->id,
            'product_id'         => $item->product_id,
            'variant_id'         => $item->variant_id,
            'unit_conversion_id' => $item->unit_conversion_id,
            'quantity'           => $qty,
            'unit_cost'          => (float) $item->unit_cost,
            'base_unit_cost'     => round($row['base_cost'], 4),
            'tax_rate'           => $rate,
        ] + $values;
    }

    private function lineTax(float $net, float $rate, bool $inclusive): float
    {
        if ($rate <= 0) {
            return 0.0;
        }

        return $inclusive ? round($net * $rate / (100 + $rate), 2) : round($net * $rate / 100, 2);
    }

    private function baseQuantity($item, float $qty): float
    {
        $factor = $item->unit_conversion_id ? (float) ($item->unitConversion?->conversion_rate ?? 1) : 1.0;

        return $qty * ($factor > 0 ? $factor : 1);
    }

    /** شامل الضريبة؟ تُستنتج من أول بند ذي ضريبة: إجماليه = صافيه (شامل) أم صافيه + ضريبة (غير شامل) */
    private function detectInclusive(Purchase $purchase): bool
    {
        foreach ($purchase->items as $item) {
            $rate = (float) $item->tax_rate;
            $net  = round((float) $item->quantity * (float) $item->unit_cost - (float) $item->discount, 2);
            if ($rate <= 0 || $net <= 0) {
                continue;
            }

            return abs((float) $item->total - $net) < abs((float) $item->total - round($net * (1 + $rate / 100), 2));
        }

        return Helper::pricingMode() === 'inclusive';
    }

    private function fmt(float $n): string
    {
        return rtrim(rtrim(number_format($n, 3, '.', ''), '0'), '.');
    }
}
