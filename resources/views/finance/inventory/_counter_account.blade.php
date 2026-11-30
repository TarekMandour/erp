{{-- حساب المخزون (حسب المستودع، للقراءة فقط) والحساب المقابل لقيد حركة المخزون اليدوية --}}
@php $defaultCounter = optional($counterAccounts->firstWhere('code', '5012'))->id; @endphp
<div class="row">
    <div class="col-md-5 mb-3">
        <label class="form-label">حساب المخزون</label>
        <input type="text" class="form-control form-control-solid" id="inventory_account_label" placeholder="يظهر بعد اختيار المستودع" readonly />
        <div class="text-muted fs-7 mt-1">يتحدد من المستودع: حسابه إن وُجد، وإلا 1103.</div>
    </div>
    <div class="col-md-7 mb-3">
        <label class="form-label required">الحساب المقابل</label>
        <select class="form-select form-select-solid" name="counter_account_id" id="counter_account_id" data-control="select2" data-placeholder="اختر الحساب المقابل">
            @foreach($counterAccounts as $acc)
                <option value="{{$acc->id}}" {{ old('counter_account_id', $defaultCounter) == $acc->id ? 'selected' : '' }}>{{$acc->code}} - {{$acc->name}}</option>
            @endforeach
        </select>
        <div class="text-muted fs-7 mt-1">يُنشأ قيد مرحّل: الوارد مدين حساب المخزون ودائن الحساب المقابل، والصادر بالعكس. للرصيد الافتتاحي اختر 3001 رأس المال.</div>
        <div class="alert alert-warning py-2 mt-2 mb-0 d-none" id="counter_inventory_warning">
            الحساب المقابل حساب مخزون أيضاً: ستتغير الكمية دون أن يتغير إجمالي قيمة المخزون في الحسابات. لنقل بضاعة بين مستودعين استخدم «تحويلات المخزون».
        </div>
        @error('counter_account_id')<div class="text-danger mt-1">{{$message}}</div>@enderror
    </div>
</div>
