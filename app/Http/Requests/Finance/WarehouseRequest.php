<?php

namespace App\Http\Requests\Finance;

use App\Models\Finance\Warehouse;
use App\Services\Finance\InventoryAccounts;
use Illuminate\Foundation\Http\FormRequest;

class WarehouseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $id = $this->input('id');
        return [
            'name'                 => 'required|string|max:255|unique:warehouses,name,' . ($id ?? 'NULL') . ',id',
            'polygon_coords'       => 'nullable|string',
            'inventory_account_id' => ['nullable', 'integer', function ($attribute, $value, $fail) use ($id) {
                $current = $id ? Warehouse::find($id) : null;
                if ($current && (int) $current->inventory_account_id === (int) $value) {
                    return;
                }
                if (! app(InventoryAccounts::class)->selectableForWarehouse()->contains('id', (int) $value)) {
                    $fail('حساب المخزون يجب أن يكون حساباً فرعياً نشطاً تحت المخزون 1103.');
                }
            }],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $current = $this->input('id') ? Warehouse::find($this->input('id')) : null;

            // الحقل المقفل لا يُرسل من الشاشة؛ نرفض فقط محاولة تغيير القيمة
            if ($current && $this->has('inventory_account_id')
                && (int) $this->input('inventory_account_id') !== (int) $current->inventory_account_id
                && $current->hasStockMovements()) {
                $validator->errors()->add('inventory_account_id', 'لا يمكن تغيير حساب المخزون بعد تسجيل حركات على المستودع، لأن رصيدها مرحّل على الحساب الحالي.');
            }
        });
    }

    public function attributes(): array
    {
        return [
            'name'                 => 'اسم المستودع',
            'inventory_account_id' => 'حساب المخزون',
            'location'             => 'الموقع',
        ];
    }
}
