<?php

namespace App\Services\Finance;

use App\Models\Finance\AccountTree;
use App\Models\Finance\BankAccount;
use App\Models\Finance\Treasury;
use App\Models\Finance\Warehouse;
use Illuminate\Support\Collection;

/**
 * مصدر واحد لتحديد حساب المخزون:
 * حساب المستودع إن وُجد، وإلا حساب المخزون في سيناريو القيد (للمستندات) أو 1103 (لغيرها).
 */
class InventoryAccounts
{
    public const ROOT_CODE = '1103';

    public function rootId(): ?int
    {
        $id = AccountTree::where('code', self::ROOT_CODE)->value('id');

        return $id ? (int) $id : null;
    }

    /**
     * معرفات 1103 وكل ما تحته. أي سطر في قواعد الترحيل على أحدها هو «سطر المخزون».
     *
     * @return int[]
     */
    public function treeIds(): array
    {
        $ids   = [];
        $level = array_filter([$this->rootId()]);

        while ($level) {
            $ids   = array_merge($ids, $level);
            $level = AccountTree::whereIn('parent_id', $level)->whereNotIn('id', $ids)->pluck('id')->all();
        }

        return array_map('intval', $ids);
    }

    /**
     * الحسابات المتاحة للمستودع: الفرعية النشطة تحت 1103 (وليست خزنة أو حساباً بنكياً)
     */
    public function selectableForWarehouse(): Collection
    {
        $financial = Treasury::pluck('account_tree_id')
            ->merge(BankAccount::pluck('account_tree_id'))->filter()->all();

        return AccountTree::whereIn('id', array_diff($this->treeIds(), [$this->rootId()]))
            ->where('is_active', true)
            ->whereDoesntHave('children')
            ->whereNotIn('id', $financial)
            ->orderBy('code')
            ->get();
    }

    public function warehouseAccountId(?int $warehouseId): ?int
    {
        if (! $warehouseId) {
            return null;
        }
        $id = Warehouse::whereKey($warehouseId)->value('inventory_account_id');

        return $id ? (int) $id : null;
    }

    /**
     * بيانات شاشتي الحركة اليدوية: الحسابات المقابلة، وحساب المخزون لكل مستودع، ومعرفات حسابات المخزون
     */
    public function movementFormData(): array
    {
        $accounts = AccountTree::get(['id', 'code', 'name'])->keyBy('id');
        $rootId   = $this->rootId();
        $sides    = [];

        foreach (Warehouse::get(['id', 'inventory_account_id']) as $warehouse) {
            $account = $accounts->get($warehouse->inventory_account_id ?: $rootId);
            if ($account) {
                $sides[$warehouse->id] = ['id' => (int) $account->id, 'label' => $account->code . ' - ' . $account->name];
            }
        }

        return [
            'counterAccounts'  => app(ManualJournalService::class)->counterAccounts(),
            'inventorySides'   => $sides,
            'inventoryTreeIds' => $this->treeIds(),
        ];
    }

    /** للعمليات التي لا تأخذ حساب المخزون من سيناريو (الحركة اليدوية والتحويل) */
    public function forWarehouse(?int $warehouseId): ?int
    {
        return $this->warehouseAccountId($warehouseId) ?? $this->rootId();
    }
}
