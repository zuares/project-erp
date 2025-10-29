<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Item;
use App\Models\ItemClass;
use App\Models\Lot;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceLine;
use App\Models\PurchasePayment;
use App\Models\Supplier;
use App\Models\SupplierItemPrice;
use App\Models\SupplierItemPriceHistory;
use App\Support\Code;
use App\Support\LotCode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PurchaseInvoiceController extends Controller
{
    /**
     * LIST / FILTER
     * View: resources/views/purchasing/index.blade.php
     * Route: purchasing.index
     */
    public function index(Request $r)
    {
        $q = trim((string) $r->get('q', ''));
        $supplierId = $r->integer('supplier_id');
        $status = $r->get('status');
        $classId = $r->integer('item_class_id');
        $unpaidOnly = (bool) $r->boolean('unpaid_only');
        $dateFrom = $r->get('date_from');
        $dateTo = $r->get('date_to');

        $query = PurchaseInvoice::query()
            ->with([
                'supplier:id,store_name',
                'operator:id,name',
            ])
            ->withSum('payments', 'amount')
            ->orderByDesc('date')
            ->orderByDesc('id');

        if ($q !== '') {
            $query->where(function ($w) use ($q) {
                $w->where('code', 'like', "%{$q}%")
                    ->orWhereHas('supplier', fn($s) => $s->where('store_name', 'like', "%{$q}%"))
                    ->orWhereHas('operator', fn($o) => $o->where('name', 'like', "%{$q}%"));
            });
        }
        if ($supplierId) {
            $query->where('supplier_id', $supplierId);
        }
        if (in_array($status, ['DRAFT', 'TERBIT', 'SEBAGIAN', 'LUNAS'], true)) {
            $query->where('status', $status);
        }
        if ($dateFrom) {$query->whereDate('date', '>=', $dateFrom);}
        if ($dateTo) {$query->whereDate('date', '<=', $dateTo);}

        if ($unpaidOnly) {
            $query->where(function ($w) {
                $w->whereColumn('paid_total', '<', 'total')
                    ->orWhereRaw('(COALESCE(paid_total, 0) = 0 AND (SELECT COALESCE(SUM(pp.amount),0)
                        FROM purchase_payments pp
                        WHERE pp.purchase_invoice_id = purchase_invoices.id) < total)');
            });
        }

        if ($classId) {
            $query->whereHas('lines', fn($l) => $l->where('item_class_id', $classId));
        }

        // Summary
        $summary = [
            'count' => (int) (clone $query)->count(),
            'total' => (float) (clone $query)->sum('total'),
            'paid_total' => 0.0,
            'outstanding' => 0.0,
        ];

        (clone $query)->select(['id', 'total', 'paid_total'])
            ->withSum('payments', 'amount')
            ->chunk(1000, function ($rows) use (&$summary) {
                foreach ($rows as $row) {
                    $paidEff = ($row->paid_total !== null)
                    ? (float) $row->paid_total
                    : (float) ($row->payments_sum_amount ?? 0);
                    $summary['paid_total'] += $paidEff;
                    $summary['outstanding'] += max(0, (float) ($row->total ?? 0) - $paidEff);
                }
            });

        // Data tabel
        $invoices = (clone $query)
            ->select(['id', 'code', 'supplier_id', 'operator_id', 'date', 'total', 'paid_total', 'status', 'note'])
            ->withSum('payments', 'amount')
            ->paginate(50)
            ->withQueryString();

        $supplierOptions = Supplier::orderBy('store_name')->get(['id', 'store_name']);
        $classOptions = ItemClass::orderBy('name')->get(['id', 'code', 'name']);

        if ($r->wantsJson()) {
            return response()->json([
                'filters' => compact('q', 'supplierId', 'status', 'classId', 'unpaidOnly', 'dateFrom', 'dateTo'),
                'summary' => $summary,
                'invoices' => $invoices,
            ]);
        }

        return view('purchasing.index', [
            'invoices' => $invoices,
            'summary' => $summary,
            'supplierOptions' => $supplierOptions,
            'classOptions' => $classOptions,
            'q' => $q,
            'supplierId' => $supplierId,
            'status' => $status,
            'classId' => $classId,
            'unpaidOnly' => $unpaidOnly,
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
        ]);
    }

    /**
     * CREATE
     * View: resources/views/purchasing/create.blade.php
     * Route: purchasing.create
     */
    public function create()
    {
        $invoiceNo = Code::next('INV-BKU', now()->toDateString());

        $suppliers = Supplier::with('itemClass:id,code,name')
            ->orderBy('store_name')
            ->get(['id', 'store_name', 'item_class_id']);

        $items = Item::orderBy('name')->get([
            'id', 'code', 'name', 'unit', 'item_class_id', 'category_id',
        ]);

        // scope "operational()" diasumsikan tersedia di model Employee
        $operators = Employee::operational()->orderBy('name')->get(['id', 'name']);

        $lastPricesBySupplier = SupplierItemPrice::query()
            ->get(['supplier_id', 'item_id', 'last_price'])
            ->groupBy('supplier_id')
            ->map(fn($rows) => $rows->pluck('last_price', 'item_id'));

        $lastPrices = SupplierItemPrice::query()
            ->select('item_id', DB::raw('MAX(last_price) as p'))
            ->groupBy('item_id')
            ->pluck('p', 'item_id');

        $classes = ItemClass::orderBy('name')->get(['id', 'code', 'name']);

        return view('purchasing.create', compact(
            'invoiceNo', 'suppliers', 'items', 'lastPrices', 'lastPricesBySupplier', 'operators'
        ));
    }

    /**
     * SHOW
     * View: resources/views/purchasing/show.blade.php
     * Route: purchasing.show
     */
    public function show($id)
    {
        $invoice = PurchaseInvoice::with([
            'supplier:id,store_name,code,phone',
            'operator:id,name',
            'lines' => fn($q) => $q->orderBy('id'),
            'lines.item:id,code,name,unit',
            'payments' => fn($q) => $q->orderByDesc('date')->orderByDesc('id'),
        ])->findOrFail($id);

        $total = (float) $invoice->total;
        $paidTotal = (float) ($invoice->paid_total ?? $invoice->payments->sum('amount'));
        $outstanding = max(0, $total - $paidTotal);

        $badge = match ($invoice->status) {
            'DRAFT' => 'badge-draft',
            'TERBIT' => 'badge-terbit',
            'SEBAGIAN' => 'badge-sebagian',
            'LUNAS' => 'badge-lunas',
            default => 'badge-terbit',
        };

        return view('purchasing.show', compact(
            'invoice', 'total', 'paidTotal', 'outstanding', 'badge'
        ));
    }

    /**
     * STORE
     * Route: purchasing.store
     * Auto-generate LOT untuk baris BKU (Bahan Baku)
     */
    public function store(Request $r)
    {
        $data = $r->validate([
            'date' => 'required|date',
            'due_date' => 'nullable|date',
            'supplier_id' => 'required|exists:suppliers,id',
            'operator_id' => 'required|exists:employees,id',
            'other_costs' => 'nullable|numeric|min:0',
            'paid_now' => 'nullable|numeric|min:0',
            'paid_account' => 'nullable|string|max:20',
            'paid_note' => 'nullable|string|max:255',
            'note' => 'nullable|string',

            'lines' => 'required|array|min:1',
            'lines.*.item_id' => 'nullable|exists:items,id',
            'lines.*.item_class_id' => 'required|exists:item_classes,id',
            'lines.*.item_name' => 'required|string',
            'lines.*.qty' => 'required|numeric|min:0.001',
            'lines.*.unit' => 'nullable|string|max:16',
            'lines.*.price' => 'required|numeric|min:0',
        ]);

        // Ambil id class BKU untuk dipakai saat loop
        $bkuId = (int) ItemClass::where('code', 'BKU')->value('id');

        return DB::transaction(function () use ($data, $bkuId) {
            $supplier = Supplier::select('id', 'item_class_id')->findOrFail($data['supplier_id']);
            $supplierClassId = (int) $supplier->item_class_id;

            $subtotal = 0;

            // Normalisasi + validasi baris
            foreach ($data['lines'] as $idx => &$l) {
                if ((int) $l['item_class_id'] !== $supplierClassId) {
                    abort(422, "Baris #" . ($idx + 1) . " tidak sesuai kelas supplier.");
                }

                if (!empty($l['item_id'])) {
                    $it = Item::select('id', 'name', 'unit', 'item_class_id')->find($l['item_id']);
                    if (!$it) {
                        abort(422, "Item di baris #" . ($idx + 1) . " tidak ditemukan.");
                    }

                    if ((int) $it->item_class_id !== (int) $l['item_class_id']) {
                        abort(422, "Kelas item baris #" . ($idx + 1) . " tidak cocok dengan master item.");
                    }
                    $l['unit'] = $it->unit ?: ($l['unit'] ?? 'pcs');
                    $l['item_name'] = $it->name;
                } else {
                    // item adhoc
                    $l['unit'] = $l['unit'] ?: 'pcs';
                }

                $subtotal += (float) $l['qty'] * (float) $l['price'];
            }
            unset($l);

            $other = (float) ($data['other_costs'] ?? 0);
            $total = $subtotal + $other;

            $code = Code::next('INV-BKU', $data['date']);

            // Header
            $inv = PurchaseInvoice::create([
                'code' => $code,
                'supplier_id' => $data['supplier_id'],
                'date' => $data['date'],
                'due_date' => $data['due_date'] ?? null,
                'subtotal' => $subtotal,
                'other_costs' => $other,
                'total' => $total,
                'paid_total' => 0,
                'status' => 'TERBIT',
                'note' => $data['note'] ?? null,
                'operator_id' => $data['operator_id'],
            ]);

            // Detail + Auto LOT
            foreach ($data['lines'] as $l) {
                // 1) baris detail
                $line = PurchaseInvoiceLine::create([
                    'purchase_invoice_id' => $inv->id,
                    'item_id' => $l['item_id'] ?? null,
                    'item_class_id' => $l['item_class_id'],
                    'item_name' => $l['item_name'],
                    'qty' => $l['qty'],
                    'unit' => $l['unit'],
                    'price' => $l['price'],
                    'total' => (float) $l['qty'] * (float) $l['price'],
                ]);

                // 2) Auto-generate LOT jika BKU + punya item master
                if (!empty($l['item_id']) && (int) $l['item_class_id'] === $bkuId) {
                    $it = Item::select('id', 'code', 'unit')->find($l['item_id']);
                    if ($it && $it->code) {
                        $lotCode = LotCode::next($it->code, $data['date']);

                        Lot::create([
                            'code' => $lotCode,
                            'item_id' => $it->id,
                            'qty' => (float) $l['qty'],
                            'unit' => $l['unit'] ?? $it->unit,
                            'date' => $data['date'],
                            'source' => 'purchasing',
                            'source_id' => $inv->id,
                        ]);

                        // jejak optional di detail jika kolom tersedia
                        if (Schema::hasColumn('purchase_invoice_lines', 'lot_code')) {
                            $line->update(['lot_code' => $lotCode]);
                        }
                    }
                }

                // 3) Tracker harga terakhir (jika item master)
                if (!empty($l['item_id'])) {
                    SupplierItemPrice::updateOrCreate(
                        ['supplier_id' => $inv->supplier_id, 'item_id' => $l['item_id']],
                        ['last_price' => $l['price'], 'last_date' => $inv->date]
                    );

                    SupplierItemPriceHistory::create([
                        'supplier_id' => $inv->supplier_id,
                        'item_id' => $l['item_id'],
                        'price' => $l['price'],
                        'date' => $inv->date,
                        'purchase_invoice_id' => $inv->id,
                    ]);
                }
            }

            // Pembayaran awal (opsional)
            $paidNow = (float) ($data['paid_now'] ?? 0);
            if ($paidNow > 0) {
                $amount = min($paidNow, $total);

                PurchasePayment::create([
                    'purchase_invoice_id' => $inv->id,
                    'date' => $data['date'],
                    'account' => $data['paid_account'] ?? 'CASH',
                    'amount' => $amount,
                    'note' => $data['paid_note'] ?? 'Pembayaran awal',
                ]);

                $this->recalcInvoicePaidAndStatus($inv->id);
            }

            return redirect()
                ->route('purchasing.index')
                ->with('success', "Faktur {$inv->code} tersimpan" . ($paidNow > 0 ? " + pembayaran awal" : ""));
        });
    }

    /**
     * TAMBAH PEMBAYARAN LANJUTAN
     * Route: purchasing.payments.store (POST /purchasing/{invoice}/payments)
     */
    public function storePayment(Request $r, PurchaseInvoice $invoice)
    {
        $data = $r->validate([
            'date' => 'required|date',
            'account' => 'required|string|max:32',
            'amount' => 'required|numeric|min:1',
            'note' => 'nullable|string|max:200',
        ]);

        return DB::transaction(function () use ($invoice, $data) {
            $currentPaid = (float) $invoice->paid_total;
            $remaining = max(0, (float) $invoice->total - $currentPaid);
            $amount = min($remaining, (float) $data['amount']);

            if ($amount <= 0) {
                return back()->with('error', 'Faktur sudah lunas atau jumlah pembayaran tidak valid.');
            }

            PurchasePayment::create([
                'purchase_invoice_id' => $invoice->id,
                'date' => $data['date'],
                'account' => $data['account'],
                'amount' => $amount,
                'note' => $data['note'] ?? null,
            ]);

            $this->recalcInvoicePaidAndStatus($invoice->id);

            return back()->with('success', "Pembayaran Rp " . number_format($amount, 0, ',', '.') . " tercatat.");
        });
    }

    /**
     * UPDATE STATUS MANUAL (opsional)
     * Route: purchasing.status.update (POST /purchasing/{invoice}/status)
     */
    public function updateStatus(Request $r, PurchaseInvoice $invoice)
    {
        $data = $r->validate([
            'status' => 'required|in:DRAFT,TERBIT,SEBAGIAN,LUNAS',
        ]);

        // Guard opsional:
        // if ($data['status'] === 'LUNAS' && ($invoice->paid_total < $invoice->total)) {
        //     return back()->with('error', "Tidak bisa set LUNAS: pembayaran belum penuh.");
        // }
        // if ($data['status'] === 'DRAFT' && $invoice->paid_total > 0) {
        //     return back()->with('error', "Tidak bisa set DRAFT: sudah ada pembayaran.");
        // }

        $invoice->update(['status' => $data['status']]);

        return back()->with('success', "Status faktur {$invoice->code} diubah ke {$data['status']}.");
    }

    /**
     * UTIL: Recalculate paid_total & status
     */
    private function recalcInvoicePaidAndStatus(int $invoiceId): void
    {
        /** @var PurchaseInvoice $inv */
        $inv = PurchaseInvoice::lockForUpdate()->findOrFail($invoiceId);

        $sum = (float) PurchasePayment::where('purchase_invoice_id', $inv->id)->sum('amount');
        $inv->paid_total = $sum;

        if ($sum <= 0) {
            $inv->status = 'TERBIT';
        } elseif ($sum + 0.5 < (float) $inv->total) { // toleransi kecil selisih pembulatan
            $inv->status = 'SEBAGIAN';
        } else {
            $inv->status = 'LUNAS';
        }

        $inv->save();
    }
}
