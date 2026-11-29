@extends('admin.layout.master')
@php $route = 'finance.orders'; @endphp
@section('css')
<link href="{{asset('dash/assets/plugins/custom/datatables/datatables.bundle.rtl.css')}}" rel="stylesheet" type="text/css" />
@endsection
@section('breadcrumb')
<div class="toolbar mb-5 mb-lg-7" id="kt_toolbar">
    <div class="page-title d-flex flex-column me-3">
        <h1 class="d-flex text-gray-900 fw-bold my-1 fs-3">الطلبات</h1>
        <ul class="breadcrumb breadcrumb-dot fw-semibold text-gray-600 fs-6 my-1">
            <li class="breadcrumb-item text-gray-600"><a href="{{route('admin.dashboard')}}" class="text-gray-600 text-hover-primary">الرئيسية</a></li>
            <li class="breadcrumb-item text-gray-600">الطلبات</li>
        </ul>
    </div>
    <div class="d-flex align-items-center py-2 py-md-1">
        {{-- Filter --}}
        <div class="me-3">
            <a href="#" class="btn btn-light fw-bold" data-kt-menu-trigger="click" data-kt-menu-placement="bottom-end">
                <i class="ki-duotone ki-filter fs-5 text-gray-500 me-1"><span class="path1"></span><span class="path2"></span></i>الفلتر
            </a>
            <div class="menu menu-sub menu-sub-dropdown w-250px w-md-320px" data-kt-menu="true" id="filter-menu">
                <div class="px-7 py-5"><div class="fs-5 text-gray-900 fw-bold">الفلتر</div></div>
                <div class="separator border-gray-200"></div>
                <div class="px-7 py-5">
                    <form id="filter-form">
                        <div class="mb-5">
                            <label class="form-label fw-semibold">العميل :</label>
                            <select class="form-select form-select-solid" id="fcustomer">
                                <option value="">الكل</option>
                                @foreach($customers as $c)
                                    <option value="{{$c->id}}">{{$c->name}} {{$c->customer_code ? '('.$c->customer_code.')' : ''}}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="mb-5">
                            <label class="form-label fw-semibold">المنتج :</label>
                            <select class="form-select form-select-solid" id="fproduct">
                                <option value=""></option>
                            </select>
                        </div>
                        <div class="mb-5">
                            <label class="form-label fw-semibold">الحالة :</label>
                            <select class="form-select form-select-solid" id="fstatus">
                                <option value="">الكل</option>
                                @foreach(\App\Models\Finance\Order::$statusLabels as $key => $label)
                                    <option value="{{$key}}">{{$label}}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="mb-5">
                            <label class="form-label fw-semibold">طريقة الدفع :</label>
                            <select class="form-select form-select-solid" id="fpayment">
                                <option value="">الكل</option>
                                @foreach(\App\Models\Finance\Order::$paymentTypeLabels as $key => $label)
                                    <option value="{{$key}}">{{$label}}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="mb-5">
                            <label class="form-label fw-semibold">من تاريخ :</label>
                            <input type="date" class="form-control form-control-solid" id="fdate_from">
                        </div>
                        <div class="mb-10">
                            <label class="form-label fw-semibold">إلى تاريخ :</label>
                            <input type="date" class="form-control form-control-solid" id="fdate_to">
                        </div>
                        <div class="d-flex justify-content-end">
                            <button type="reset" class="btn btn-sm btn-light me-2" data-kt-menu-dismiss="true">إلغاء</button>
                            <button type="submit" class="btn btn-sm btn-primary" data-kt-menu-dismiss="true">تطبيق</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
        {{-- Import --}}
        <button type="button" class="btn btn-light-success fw-bold me-3" data-bs-toggle="modal" data-bs-target="#importModal">
            <i class="ki-duotone ki-file-up fs-3 me-1"><span class="path1"></span><span class="path2"></span></i> استيراد
        </button>
        {{-- New --}}
        <a href="{{route($route.'.create')}}" class="btn btn-dark fw-bold">
            <i class="ki-duotone ki-plus fs-2"></i> طلب جديد
        </a>
    </div>
</div>
@endsection

@section('content')
<div class="content flex-column-fluid" id="kt_content">
    @foreach(['success','warning','error'] as $type)
        @if(session($type))
        <div class="alert alert-{{$type === 'error' ? 'danger' : $type}} alert-dismissible fade show mb-5">
            {{session($type)}}
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        @endif
    @endforeach

    <div class="card">
        <div class="card-header border-0 pt-6">
            <div class="card-title">
                <div class="d-flex align-items-center position-relative my-1">
                    <i class="ki-duotone ki-magnifier fs-3 position-absolute ms-5"><span class="path1"></span><span class="path2"></span></i>
                    <input type="text" id="search" class="form-control form-control-solid w-250px ps-13" placeholder="البحث برقم الطلب ..." />
                </div>
            </div>
        </div>
        <div class="card-body py-4">
            <div class="table-responsive">
                <table class="table align-middle table-hover table-row-dashed fs-6 gy-5" id="kt_table_list">
                    <thead>
                        <tr class="text-start text-dark bg-light-dark fw-bold fs-5 text-uppercase gs-0">
                            <th class="w-50px">#</th>
                            <th>رقم الطلب</th>
                            <th>العميل</th>
                            <th>المستودع</th>
                            <th>التاريخ</th>
                            <th>طريقة الدفع</th>
                            <th>الإجمالي</th>
                            <th>المدفوع</th>
                            <th>المتبقي</th>
                            <th>الحالة</th>
                            <th class="min-w-100px">الإجراءات</th>
                        </tr>
                    </thead>
                    <tbody class="text-gray-800 fw-semibold"></tbody>
                </table>
            </div>
        </div>
    </div>
</div>

{{-- Import Modal --}}
<div class="modal fade" id="importModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold">استيراد طلبات من Excel</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form action="{{route($route.'.import')}}" method="POST" enctype="multipart/form-data">
                @csrf
                <div class="modal-body">
                    <div class="alert alert-info d-flex align-items-center mb-5">
                        <i class="ki-duotone ki-information fs-2 me-3"><span class="path1"></span><span class="path2"></span><span class="path3"></span></i>
                        <div>
                            يمكنك تحميل
                            <a href="{{route($route.'.template')}}" class="fw-bold text-primary">قالب الملف</a>
                            لمعرفة التنسيق الصحيح. سيتم التحقق من المخزون تلقائياً.
                        </div>
                    </div>
                    <div class="fv-row mb-0">
                        <label class="form-label required">اختر الملف (xlsx / xls / csv)</label>
                        <input type="file" name="file" class="form-control form-control-solid" accept=".xlsx,.xls,.csv" required>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">إلغاء</button>
                    <button type="submit" class="btn btn-success fw-bold">
                        <i class="ki-duotone ki-file-up fs-3 me-1"><span class="path1"></span><span class="path2"></span></i>
                        استيراد
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
@endsection

@section('script')
<script src="{{asset('dash/assets/plugins/custom/datatables/datatables.bundle.js')}}"></script>
<script>
$(function () {
    // dropdownParent داخل قائمة الفلتر: وإلا يُعتبر الاختيار نقرة خارجها فتُغلق
    $('#fproduct').select2({
        dropdownParent: $('#filter-menu'),
        placeholder: 'الكل — اكتب اسم المنتج أو رمزه',
        allowClear: true,
        width: '100%',
        ajax: {
            url: "{{ route($route.'.ajax.filter_products') }}",
            dataType: 'json',
            delay: 250,
            data: function (p) { return {search: p.term, page: p.page || 1}; }
        }
    });

    var table = $('#kt_table_list').DataTable({
        processing: false, searching: false, serverSide: true, pageLength: 25, sort: false,
        language: {"loadingRecords": "انتظر لحظات ..."},
        ajax: {
            url: "{{ route($route.'.index') }}",
            data: function (d) {
                d.search     = $('#search').val();
                d.fcustomer  = $('#fcustomer').val();
                d.fproduct   = $('#fproduct').val();
                d.fstatus    = $('#fstatus').val();
                d.fpayment   = $('#fpayment').val();
                d.fdate_from = $('#fdate_from').val();
                d.fdate_to   = $('#fdate_to').val();
            }
        },
        lengthMenu: [[10, 25, 50, 100], ['10', '25', '50', '100']],
        columns: [
            {data: 'DT_RowIndex',    orderable: false, searchable: false},
            {data: 'order_number',   orderable: false},
            {data: 'customer_name',  orderable: false},
            {data: 'warehouse_name', orderable: false},
            {data: 'date',           orderable: false},
            {data: 'payment_label',  orderable: false},
            {data: 'total_fmt',      orderable: false},
            {data: 'paid_fmt',       orderable: false},
            {data: 'remaining_fmt',  orderable: false},
            {data: 'status_badge',   orderable: false},
            {data: 'action',         orderable: false, searchable: false},
        ]
    });

    $('#search').on('keyup', function () { table.draw(); });
    $('#filter-form').on('submit', function (e) { e.preventDefault(); table.ajax.reload(); });
    $('#filter-form').on('reset', function () {
        $(this).find('select').val('');
        $('#fproduct').val(null).trigger('change');
        $(this).find('input[type=date]').val('');
        table.ajax.reload();
    });
});
</script>
@endsection
