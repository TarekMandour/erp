<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Model;

class PurchaseReturnItem extends Model
{
    protected $fillable = [
        'purchase_return_id',
        'purchase_item_id',
        'product_id',
        'variant_id',
        'unit_conversion_id',
        'quantity',
        'unit_cost',
        'base_unit_cost',
        'removed_unit_cost',
        'gross',
        'discount',
        'subtotal',
        'tax_rate',
        'tax',
        'total',
    ];

    protected $casts = [
        'quantity'          => 'decimal:3',
        'unit_cost'         => 'decimal:2',
        'base_unit_cost'    => 'decimal:4',
        'removed_unit_cost' => 'decimal:4',
        'gross'             => 'decimal:2',
        'discount'          => 'decimal:2',
        'subtotal'          => 'decimal:2',
        'tax_rate'          => 'decimal:2',
        'tax'               => 'decimal:2',
        'total'             => 'decimal:2',
    ];

    public function purchaseReturn()
    {
        return $this->belongsTo(PurchaseReturn::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function variant()
    {
        return $this->belongsTo(ProductVariant::class);
    }

    public function unitConversion()
    {
        return $this->belongsTo(UnitConversion::class);
    }
}
