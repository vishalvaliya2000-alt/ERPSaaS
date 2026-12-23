<?php

namespace App\Http\Controllers;

use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\ProductionBatch;
use App\Services\TenantManager;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class ProductionController extends Controller
{
    public function index(Request $request)
    {
        Gate::authorize('viewAny', ProductionBatch::class);

        $search = trim((string) $request->query('q', ''));
        $status = (string) $request->query('status', 'ALL');

        $stocksQuery = InventoryStock::with('product.category')->orderByDesc('current_stock_qty');
        if ($search !== '') {
            $stocksQuery->where(function ($q) use ($search) {
                $q->where('godown_location', 'like', "%{$search}%")
                    ->orWhereHas('product', function ($pq) use ($search) {
                        $pq->where('product_name', 'like', "%{$search}%")
                            ->orWhere('product_code', 'like', "%{$search}%");
                    });
            });
        }
        $stocks = $stocksQuery->get();

        $batchesQuery = ProductionBatch::with('product.category')
            ->orderByDesc('production_date')
            ->orderByDesc('id');

        if ($search !== '') {
            $batchesQuery->where(function ($q) use ($search) {
                $q->where('batch_number', 'like', "%{$search}%")
                    ->orWhere('raw_lot_number', 'like', "%{$search}%")
                    ->orWhere('sensory_grade', 'like', "%{$search}%")
                    ->orWhereHas('product', function ($pq) use ($search) {
                        $pq->where('product_name', 'like', "%{$search}%")
                            ->orWhere('product_code', 'like', "%{$search}%");
                    });
            });
        }

        if ($status !== '' && $status !== 'ALL') {
            $batchesQuery->where('status', $status);
        }

        $batches = $batchesQuery->paginate(10)->withQueryString();
        $products = Product::where('is_active', true)->orderBy('product_code')->get();

        // Full-tenant KPI totals (unaffected by search/pagination)
        $totalStockKg = (float) InventoryStock::sum('current_stock_qty');
        $lowStockCount = InventoryStock::whereColumn('current_stock_qty', '<=', 'min_threshold_qty')->count();
        $totalBatchesCount = ProductionBatch::count();

        return view('production.index', compact(
            'stocks',
            'batches',
            'products',
            'totalStockKg',
            'lowStockCount',
            'totalBatchesCount',
            'search',
            'status'
        ));
    }

    public function storeBatch(Request $request)
    {
        Gate::authorize('create', ProductionBatch::class);

        $tenantId = TenantManager::getTenantId();

        $validated = $request->validate([
            'product_id' => [
                'required',
                Rule::exists('products', 'id')->where('tenant_id', $tenantId),
            ],
            'batch_qty' => 'required|numeric|min:10',
            'moisture_percentage' => 'nullable|numeric|min:0|max:100',
            'sensory_grade' => 'nullable|string|max:120',
            'raw_lot_number' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:2000',
        ]);

        DB::beginTransaction();
        try {
            $prod = Product::where('tenant_id', $tenantId)->findOrFail($validated['product_id']);
            $prefix = 'B-'.$prod->product_code.'-'.date('dmy').'-';

            $existingBatches = ProductionBatch::where('tenant_id', $tenantId)
                ->where('batch_number', 'like', $prefix.'%')
                ->lockForUpdate()
                ->pluck('batch_number');

            $maxSeq = 0;
            foreach ($existingBatches as $existingNo) {
                if (preg_match('/^'.preg_quote($prefix, '/').'(\d+)$/', $existingNo, $m)) {
                    $seq = (int) $m[1];
                    if ($seq > $maxSeq) {
                        $maxSeq = $seq;
                    }
                }
            }

            $nextSeq = $maxSeq + 1;
            do {
                $batchNo = $prefix.str_pad((string) $nextSeq, 3, '0', STR_PAD_LEFT);
                $collision = ProductionBatch::where('tenant_id', $tenantId)
                    ->where('batch_number', $batchNo)
                    ->lockForUpdate()
                    ->exists();
                $nextSeq++;
            } while ($collision);

            $batch = ProductionBatch::create([
                'tenant_id' => $tenantId,
                'batch_number' => $batchNo,
                'product_id' => $prod->id,
                'production_date' => Carbon::now(),
                'batch_qty' => $validated['batch_qty'],
                'available_qty' => $validated['batch_qty'],
                'moisture_percentage' => $validated['moisture_percentage'] ?? 5.0,
                'sensory_grade' => $validated['sensory_grade'] ?: 'Premium Export Grade',
                'raw_lot_number' => $validated['raw_lot_number'] ?: ('LOT-'.date('Ymd')),
                'status' => 'QUALITY_APPROVED',
                'notes' => $validated['notes'] ?? null,
            ]);

            $stock = InventoryStock::firstOrCreate(
                ['product_id' => $prod->id],
                [
                    'tenant_id' => $tenantId,
                    'current_stock_qty' => 0,
                    'min_threshold_qty' => 5000,
                    'godown_location' => 'Bhavnagar Plant Godown A',
                ]
            );
            $stock->increment('current_stock_qty', $validated['batch_qty']);
            $stock->update(['last_audited_at' => Carbon::now()]);

            DB::commit();

            return redirect()->route('production.index')
                ->with('success', "Batch {$batchNo} ({$batch->batch_qty} KG) registered and added to stock!");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Failed to create production batch: '.$e->getMessage(), [
                'exception' => $e,
            ]);

            return back()->withInput()->with('error', 'Failed to register batch: '.$e->getMessage());
        }
    }
}
