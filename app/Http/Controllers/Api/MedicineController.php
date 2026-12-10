<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\MedicineResource;
use App\Models\Medicine;
use App\Models\MedicineStockLog;
use App\Models\Setting;
use App\Services\ActivityLogService;
use App\Traits\ApiResponse;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MedicineController extends Controller
{
    use ApiResponse;

    public function index(Request $request)
    {
        $query = ($request->boolean('only_trashed') && in_array($request->user()?->role, ['admin', 'pharmacist'], true))
            ? Medicine::onlyTrashed()
            : Medicine::query();

        if ($request->filled('search')) {
            $query->where('name', 'like', '%' . $request->search . '%');
        }

        if ($request->has('page') || $request->has('per_page') || $request->has('paginate')) {
            $limit = (int) $request->input('per_page', 20);
            $paginator = $query->paginate($limit);
            return $this->paginatedResponse(
                $paginator,
                MedicineResource::collection($paginator),
                'Daftar obat berhasil diambil'
            );
        }

        return $this->successResponse(MedicineResource::collection($query->get()), 'Daftar obat berhasil diambil');
    }

    public function lowStock(Request $request)
    {
        $threshold = (int) $request->input('threshold', Setting::getValue('low_stock_threshold', 10));
        $medicines = Medicine::where('stock', '<=', $threshold)->orderBy('stock')->get();

        return $this->successResponse([
            'threshold' => $threshold,
            'count'     => $medicines->count(),
            'items'     => MedicineResource::collection($medicines),
        ], 'Daftar obat dengan stok menipis berhasil diambil');
    }

    public function stockLogs(Request $request, $id)
    {
        try {
            $medicine = Medicine::findOrFail($id);
            $limit = (int) $request->input('per_page', 20);
            $paginator = MedicineStockLog::with(['user:id,name,role', 'payment:id,transaction_number'])
                ->where('medicine_id', $medicine->id)
                ->latest()
                ->paginate($limit);

            return $this->paginatedResponse($paginator, null, "Riwayat mutasi stok obat '{$medicine->name}' berhasil diambil");
        } catch (Exception $e) {
            return $this->errorResponse('Data obat tidak ditemukan', 404);
        }
    }

    public function show($id)
    {
        try {
            $medicine = Medicine::findOrFail($id);
            return $this->successResponse(new MedicineResource($medicine), 'Detail obat ditemukan');
        } catch (Exception $e) {
            return $this->errorResponse('Data obat tidak ditemukan', 404);
        }
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|unique:medicines,name',
            'stock' => 'required|integer|min:0',
            'unit' => 'required|string',
            'price' => 'required|numeric|min:0',
        ]);

        try {
            return DB::transaction(function () use ($validated, $request) {
                $medicine = Medicine::create($validated);

                if ($medicine->stock > 0) {
                    MedicineStockLog::create([
                        'medicine_id'     => $medicine->id,
                        'user_id'         => $request->user()?->id,
                        'type'            => 'in',
                        'quantity_change' => $medicine->stock,
                        'stock_before'    => 0,
                        'stock_after'     => $medicine->stock,
                        'notes'           => 'Stok awal obat baru',
                    ]);
                }

                ActivityLogService::log('medicine.create', "Menambahkan obat baru '{$medicine->name}'", $medicine, $validated);

                return $this->successResponse(new MedicineResource($medicine), 'Obat baru berhasil ditambahkan', 201);
            });
        } catch (Exception $e) {
            return $this->errorResponse('Gagal menambahkan obat: ' . $e->getMessage(), 500);
        }
    }

    public function restock(Request $request, $id)
    {
        $validated = $request->validate([
            'quantity' => 'required|integer|min:1',
            'notes'    => 'nullable|string|max:255',
        ]);

        try {
            return DB::transaction(function () use ($validated, $request, $id) {
                $medicine = Medicine::lockForUpdate()->findOrFail($id);
                $before = (int) $medicine->stock;
                $medicine->increment('stock', $validated['quantity']);
                $after = $before + (int) $validated['quantity'];

                $log = MedicineStockLog::create([
                    'medicine_id'     => $medicine->id,
                    'user_id'         => $request->user()?->id,
                    'type'            => 'in',
                    'quantity_change' => (int) $validated['quantity'],
                    'stock_before'    => $before,
                    'stock_after'     => $after,
                    'notes'           => $validated['notes'] ?? 'Restock obat',
                ]);

                ActivityLogService::log(
                    'medicine.restock',
                    "Restock obat '{$medicine->name}' (+{$validated['quantity']} {$medicine->unit})",
                    $medicine,
                    ['stock_before' => $before, 'stock_after' => $after]
                );

                return $this->successResponse([
                    'medicine'  => new MedicineResource($medicine->fresh()),
                    'stock_log' => $log,
                ], 'Stok obat berhasil ditambahkan');
            });
        } catch (Exception $e) {
            return $this->errorResponse('Gagal menambah stok obat: ' . $e->getMessage(), 404);
        }
    }

    public function update(Request $request, $id)
    {
        $validated = $request->validate([
            'name' => 'sometimes|required|string|unique:medicines,name,' . $id,
            'stock' => 'sometimes|required|integer|min:0',
            'unit' => 'sometimes|required|string',
            'price' => 'sometimes|required|numeric|min:0',
            'notes' => 'sometimes|nullable|string|max:255',
        ]);

        try {
            return DB::transaction(function () use ($validated, $request, $id) {
                $medicine = Medicine::lockForUpdate()->findOrFail($id);
                $before = (int) $medicine->stock;
                $notes = $validated['notes'] ?? 'Penyesuaian stok manual';
                unset($validated['notes']);

                $medicine->update($validated);

                if (isset($validated['stock']) && (int) $validated['stock'] !== $before) {
                    $after = (int) $validated['stock'];
                    MedicineStockLog::create([
                        'medicine_id'     => $medicine->id,
                        'user_id'         => $request->user()?->id,
                        'type'            => 'adjustment',
                        'quantity_change' => $after - $before,
                        'stock_before'    => $before,
                        'stock_after'     => $after,
                        'notes'           => $notes,
                    ]);
                }

                ActivityLogService::log('medicine.update', "Memperbarui data obat '{$medicine->name}'", $medicine, $validated);

                return $this->successResponse(new MedicineResource($medicine), 'Data obat berhasil diperbarui');
            });
        } catch (Exception $e) {
            return $this->errorResponse('Gagal memperbarui data obat: ' . $e->getMessage(), 500);
        }
    }

    public function destroy($id)
    {
        try {
            $medicine = Medicine::findOrFail($id);
            $medicine->delete();
            ActivityLogService::log('medicine.delete', "Menghapus obat '{$medicine->name}' (soft delete)", $medicine);
            return $this->successResponse(null, 'Obat berhasil dihapus (soft delete)');
        } catch (Exception $e) {
            return $this->errorResponse('Gagal menghapus obat: ' . $e->getMessage(), 500);
        }
    }

    public function restore($id)
    {
        try {
            $medicine = Medicine::onlyTrashed()->findOrFail($id);
            $medicine->restore();
            ActivityLogService::log('medicine.restore', "Memulihkan obat '{$medicine->name}'", $medicine);
            return $this->successResponse(new MedicineResource($medicine), 'Obat berhasil dikembalikan');
        } catch (Exception $e) {
            return $this->errorResponse('Gagal mengembalikan obat', 404);
        }
    }
}
