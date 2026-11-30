<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Model;

class Warehouse extends Model
{
    protected $table = 'warehouses';

    protected $fillable = [
        'name',
        'inventory_account_id',
        'is_active',
        'location',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'location'  => 'array',
    ];

    public function inventoryAccount()
    {
        return $this->belongsTo(AccountTree::class, 'inventory_account_id');
    }

    /** بعد أول حركة لا يُغيَّر حساب المخزون: رصيدها مرحّل على الحساب السابق */
    public function hasStockMovements(): bool
    {
        return $this->exists && (
            InventoryItem::where('warehouse_id', $this->id)->where('quantity', '!=', 0)->exists()
            || InventoryTransaction::where('warehouse_id', $this->id)->exists()
            || WarehouseTransaction::where('warehouse_id', $this->id)->exists()
        );
    }
}
