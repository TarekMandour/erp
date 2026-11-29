<?php

namespace App\Http\Controllers\Finance;

use App\Helpers\Helper;
use App\Http\Controllers\Controller;
use App\Models\Finance\InventoryItem;
use App\Models\Finance\Purchase;
use App\Models\Finance\PurchaseReturn;
use App\Models\Finance\Supplier;
use App\Services\Finance\PurchaseReturnCalculator;
use App\Services\Finance\PurchaseReturnService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Yajra\DataTables\Facades\DataTables;

/**
 * مرتجعات المشتريات: مستند مستقل يُنشأ من فاتورة شراء ولا يُعدَّل (يُلغى فقط).
 */
class PurchaseReturnsController extends Controller
{
    private string $route = 'finance.purchase_returns';

    public function __construct(
        private PurchaseReturnService $service,
        private PurchaseReturnCalculator $calculator,
    ) {
    }

    // -------------------------------------------------------
    // Index — DataTables
    // -------------------------------------------------------
    public function index(Request $request)
    {
        if ($request->ajax()) {
            $query = PurchaseReturn::with(['supplier:id,company_name,name', 'purchase:id,purchase_number'])
                ->select('purchase_returns.*');

            if ($request->filled('fsupplier')) {
                $query->where('supplier_id', $request->fsupplier);
            }
            if ($request->filled('fstatus')) {
                $query->where('status', $request->fstatus);
            }
            if ($request->filled('fdate_from')) {
                $query->whereDate('date', '>=', $request->fdate_from);
            }
            if ($request->filled('fdate_to')) {
                $query->whereDate('date', '<=', $request->fdate_to);
            }
            if ($request->filled('search')) {
                $s = '%' . $request->search . '%';
                $query->where(fn ($q) => $q->where('return_number', 'like', $s)
                    ->orWhereHas('purchase', fn ($p) => $p->where('purchase_number', 'like', $s)));
            }

            return DataTables::of($query->orderByDesc('id'))
                ->addIndexColumn()
                ->addColumn('purchase_number', fn ($row) => $row->purchase
                    ? '<a href="' . route('finance.purchases.show', $row->purchase_id) . '">' . e($row->purchase->purchase_number) . '</a>'
                    : '—')
                ->addColumn('supplier_name', fn ($row) => $row->supplier?->company_name ?: ($row->supplier?->name ?? '—'))
                ->addColumn('date_fmt', fn ($row) => $row->date?->format('Y-m-d'))
                ->addColumn('total_fmt', fn ($row) => number_format((float) $row->total, 2) . ' ر.س')
                ->addColumn('paid_fmt', fn ($row) => number_format((float) $row->paid, 2) . ' ر.س')
                ->addColumn('status_badge', fn ($row) => '<span class="badge ' . $row->status_badge . '">' . $row->status_label . '</span>')
                ->addColumn('action', fn ($row) =>
                    '<a href="' . route($this->route . '.show', $row->id) . '" class="btn btn-xs btn-icon btn-light-success" title="عرض وطباعة"><i class="ki-duotone ki-printer fs-4"><span class="path1"></span><span class="path2"></span><span class="path3"></span></i></a>')
                ->rawColumns(['purchase_number', 'status_badge', 'action'])
                ->make(true);
        }

        $suppliers = Supplier::select('id', 'company_name', 'name')->orderBy('company_name')->get();

        return view('finance.purchase_returns.index', compact('suppliers'));
    }

    // -------------------------------------------------------
    // Create — اختيار الفاتورة ثم الكميات
    // -------------------------------------------------------
    public function create(Request $request)
    {
        $purchase = null;

        if ($request->filled('purchase_id') || $request->filled('purchase_number')) {
            $purchase = Purchase::with('supplier:id,company_name,name', 'warehouse:id,name')
                ->when($request->filled('purchase_id'), fn ($q) => $q->where('id', $request->purchase_id))
                ->when(! $request->filled('purchase_id'), fn ($q) => $q->where('purchase_number', trim($request->purchase_number)))
                ->first();

            if (! $purchase) {
                return redirect()->route($this->route . '.create')->with('error', 'لم يُعثر على فاتورة شراء بهذا الرقم.');
            }
            if ($purchase->status !== 'received') {
                return redirect()->route($this->route . '.create')
                    ->with('error', 'لا يمكن إنشاء مرتجع للفاتورة ' . $purchase->purchase_number . ' — حالتها: ' . $purchase->status_label . '.');
            }
        }

        $ctx   = $purchase ? $this->calculator->context($purchase) : null;
        $stock = [];

        if ($ctx) {
            // المتاح في مستودع الفاتورة بوحدة البند (للعرض فقط؛ الخادم يفحصه عند الحفظ)
            foreach ($ctx['rows'] as $id => $row) {
                $item   = $row['item'];
                $factor = $item->unit_conversion_id ? (float) ($item->unitConversion?->conversion_rate ?: 1) : 1.0;
                $base   = (float) InventoryItem::where('warehouse_id', $purchase->warehouse_id)
                    ->where('product_id', $item->product_id)
                    ->when($item->variant_id, fn ($q) => $q->where('variant_id', $item->variant_id), fn ($q) => $q->whereNull('variant_id'))
                    ->value('quantity');
                $stock[$id] = round($base / ($factor > 0 ? $factor : 1), 3);
            }
        }

        return view('finance.purchase_returns.create', compact('purchase', 'ctx', 'stock'));
    }

    // -------------------------------------------------------
    // Preview — حساب الخادم لعرضه قبل الحفظ
    // -------------------------------------------------------
    public function preview(Request $request)
    {
        $purchase = Purchase::findOrFail($request->purchase_id);

        try {
            $calc = $this->calculator->calculate($purchase, (array) $request->input('quantities', []));
        } catch (ValidationException $e) {
            return response()->json(['ok' => false, 'message' => collect($e->errors())->flatten()->first()], 422);
        }

        $ctx = $this->calculator->context($purchase);

        return response()->json([
            'ok'             => true,
            'is_full'        => $calc['is_full'],
            'header'         => $calc['header'],
            'items'          => $calc['items'],
            'default_refund' => $this->calculator->defaultRefund($purchase, $calc['header']['total'], $ctx['prior']['paid']),
        ]);
    }

    // -------------------------------------------------------
    // Store
    // -------------------------------------------------------
    public function store(Request $request)
    {
        $request->validate([
            'purchase_id'  => 'required|exists:purchases,id',
            'date'         => 'required|date',
            'quantities'   => 'required|array',
            'quantities.*' => 'nullable|numeric|min:0',
            'paid'         => 'nullable|numeric|min:0',
            'notes'        => 'nullable|string|max:2000',
        ], [
            'quantities.required' => 'حدّد كمية مرتجعة لبند واحد على الأقل.',
        ]);

        $purchase = Purchase::findOrFail($request->purchase_id);

        try {
            $return = $this->service->create($purchase, [
                'quantities' => $request->quantities,
                'date'       => $request->date,
                'paid'       => $request->input('paid'),
                'notes'      => $request->notes,
            ]);
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors($e->errors());
        } catch (\Throwable $e) {
            report($e);

            return back()->withInput()->with('error', 'تعذّر حفظ المرتجع ولم يُطبَّق أي أثر: ' . $e->getMessage());
        }

        return redirect()->route($this->route . '.show', $return->id)->with('success', 'تم تسجيل المرتجع ' . $return->return_number . ' بنجاح.');
    }

    // -------------------------------------------------------
    // Show
    // -------------------------------------------------------
    public function show($id)
    {
        $data = PurchaseReturn::with([
            'supplier', 'warehouse:id,name', 'purchase',
            'items.product:id,name,sku,unit_id', 'items.variant:id,product_id,sku', 'items.unitConversion',
        ])->findOrFail($id);

        $settings = Helper::settings();

        return view('finance.purchase_returns.show', compact('data', 'settings'));
    }

    // -------------------------------------------------------
    // Cancel
    // -------------------------------------------------------
    public function cancel(Request $request)
    {
        $return = PurchaseReturn::findOrFail($request->id);

        try {
            $this->service->cancel($return, $request->input('notes'));
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', 'تعذّر إلغاء المرتجع ولم يُطبَّق أي أثر: ' . $e->getMessage());
        }

        return redirect()->route($this->route . '.show', $return->id)->with('success', 'تم إلغاء المرتجع وعكس آثاره.');
    }
}
