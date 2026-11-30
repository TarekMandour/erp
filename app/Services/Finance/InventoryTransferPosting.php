<?php

namespace App\Services\Finance;

use App\Models\Finance\InventoryTransfer;
use App\Models\Finance\JournalEntry;

/**
 * قيد التحويل المخزني: مدين مخزون المستودع المستلم / دائن مخزون المرسل، بمتوسط التكلفة.
 * لا قيد إن كان للمستودعين نفس الحساب، لأن رصيد الحسابات لا يتغير.
 */
class InventoryTransferPosting
{
    public function __construct(private ManualJournalService $journal, private InventoryAccounts $accounts)
    {
    }

    public function post(InventoryTransfer $transfer, float $value, string $description): ?JournalEntry
    {
        $from = $this->accounts->forWarehouse((int) $transfer->from_warehouse_id);
        $to   = $this->accounts->forWarehouse((int) $transfer->to_warehouse_id);

        if ($from === $to || $value <= 0) {
            return null;
        }

        $lines = [
            ['account_tree_id' => $to,   'debit' => $value, 'credit' => 0,      'description' => $description],
            ['account_tree_id' => $from, 'debit' => 0,      'credit' => $value, 'description' => $description],
        ];
        $this->journal->validateLines($lines, true, 'from_warehouse_id', [$from, $to]);

        $entry = JournalEntry::create([
            'entry_number'   => $this->journal->nextEntryNumber(),
            'entry_type'     => 'inventory_transfer',
            'date'           => now()->toDateString(),
            'description'    => $description,
            'reference_type' => InventoryTransfer::class,
            'reference_id'   => $transfer->id,
            'created_by'     => auth()->guard('admin')->id(),
            'status'         => 'posted',
        ]);
        $this->journal->replaceItems($entry, $lines);

        return $entry;
    }
}
