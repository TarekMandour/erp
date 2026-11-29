<?php

namespace App\Models\Finance;

use App\Traits\Finance\HasJournalEntry;
use Illuminate\Database\Eloquent\Model;

/**
 * مرتجع مشتريات: مستند مستقل يُنشأ من فاتورة شراء مستلمة ولا يعدّلها.
 * يُرحَّل بسيناريوهات PURCHASE_RETURN_* (نوع القيد purchase_return).
 */
class PurchaseReturn extends Model
{
    use HasJournalEntry;

    protected $fillable = [
        'return_number',
        'purchase_id',
        'supplier_id',
        'warehouse_id',
        'date',
        'payment_type',
        'bank_account_id',
        'status',
        'is_full',
        'notes',
        'subtotal',
        'discount',
        'tax',
        'total',
        'paid',
        'cost_variance',
        'created_by',
    ];

    protected $casts = [
        'date'          => 'date',
        'is_full'       => 'boolean',
        'subtotal'      => 'decimal:2',
        'discount'      => 'decimal:2',
        'tax'           => 'decimal:2',
        'total'         => 'decimal:2',
        'paid'          => 'decimal:2',
        'cost_variance' => 'decimal:2',
    ];

    public static array $statusLabels = [
        'confirmed' => 'مؤكد',
        'cancelled' => 'ملغي',
    ];

    public static array $statusBadges = [
        'confirmed' => 'badge-light-success',
        'cancelled' => 'badge-light-danger',
    ];

    public function purchase()
    {
        return $this->belongsTo(Purchase::class);
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function bankAccount()
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function items()
    {
        return $this->hasMany(PurchaseReturnItem::class);
    }

    public function getStatusLabelAttribute(): string
    {
        return static::$statusLabels[$this->status] ?? $this->status;
    }

    public function getStatusBadgeAttribute(): string
    {
        return static::$statusBadges[$this->status] ?? 'badge-light-secondary';
    }

    /** ما يخفض ما علينا للمورد في المحفظة والقيد (الإجمالي − المسترد) */
    public function getPayableReductionAttribute(): float
    {
        return round((float) $this->total - (float) $this->paid, 2);
    }

    public static function generateNumber(): string
    {
        $last = static::orderByDesc('id')->value('return_number');
        if (! $last) {
            return 'PR-0001';
        }

        return 'PR-' . str_pad(((int) substr($last, 3)) + 1, 4, '0', STR_PAD_LEFT);
    }

    // =========================================================================
    //  HasJournalEntry overrides
    // =========================================================================

    public function getScenarioCode(): string
    {
        return 'PURCHASE_RETURN_' . strtoupper($this->payment_type ?? 'CASH');
    }

    public function getFallbackScenarioCode(): string
    {
        return 'PURCHASE_RETURN_CASH';
    }

    public function getOperationType(): string
    {
        return 'purchase_return';
    }

    public function getEntryType(): string
    {
        return 'purchase_return';
    }

    /** بادئة ترقيم القيد (يستخدمها JournalEntryBuilder إن وُجدت) */
    public function getEntryPrefix(): string
    {
        return 'PRT';
    }

    public function isReceiptType(): bool
    {
        return true;
    }

    public function getTransactionAmount(): float
    {
        return (float) ($this->total ?? 0);
    }

    public function getPaymentTypeLabel(): string
    {
        return Purchase::$paymentTypeLabels[$this->payment_type] ?? ($this->payment_type ?? '');
    }

    public function getPostableDescription(): string
    {
        return "مرتجع مشتريات رقم {$this->return_number} عن فاتورة {$this->purchase?->purchase_number}";
    }
}
