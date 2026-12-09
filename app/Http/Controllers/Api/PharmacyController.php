<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentResource;
use App\Jobs\SendFcmNotificationJob;
use App\Models\MedicineStockLog;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\User;
use App\Services\ActivityLogService;
use App\Traits\ApiResponse;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PharmacyController extends Controller
{
    use ApiResponse;

    public function index(Request $request)
    {
        $query = Payment::with(['queue.polyclinic', 'queue.patient.user', 'examination.prescriptionItems.medicine'])
            ->where('status', 'paid');

        if ($request->boolean('dispensed')) {
            $query->whereNotNull('dispensed_at');
        } else {
            $query->whereNull('dispensed_at');
        }

        if ($request->filled('date')) {
            $query->whereHas('queue', function ($q) use ($request) {
                $q->whereDate('date', $request->date);
            });
        }

        if ($request->has('page') || $request->has('per_page') || $request->has('paginate')) {
            $limit = (int) $request->input('per_page', 20);
            $paginator = $query->paginate($limit);
            return $this->paginatedResponse(
                $paginator,
                PaymentResource::collection($paginator),
                'Daftar antrean resep obat apotek berhasil diambil'
            );
        }

        return $this->successResponse(
            PaymentResource::collection($query->get()),
            'Daftar antrean resep obat apotek berhasil diambil'
        );
    }

    public function dispense(Request $request, $paymentId)
    {
        try {
            return DB::transaction(function () use ($request, $paymentId) {
                $payment = Payment::with(['examination.prescriptionItems.medicine', 'queue.patient.user'])->findOrFail($paymentId);

                if ($payment->status !== 'paid') {
                    return $this->errorResponse('Obat tidak dapat diserahkan karena pembayaran belum lunas.', 400);
                }

                if ($payment->dispensed_at !== null) {
                    return $this->errorResponse('Resep obat ini sudah diserahkan sebelumnya.', 400);
                }

                $examination = $payment->examination;
                if (!$examination || $examination->prescriptionItems->isEmpty()) {
                    return $this->errorResponse('Data resep obat tidak ditemukan.', 404);
                }

                foreach ($examination->prescriptionItems as $item) {
                    $medicine = $item->medicine;
                    if ($medicine->stock < $item->quantity) {
                        return $this->errorResponse("Stok obat '{$medicine->name}' tidak mencukupi. Sisa stok: {$medicine->stock}.", 422);
                    }
                }

                $lowStockThreshold = (int) Setting::getValue('low_stock_threshold', 10);
                $lowStockMedicines = [];

                foreach ($examination->prescriptionItems as $item) {
                    $medicine = $item->medicine;
                    $before = (int) $medicine->stock;
                    $medicine->decrement('stock', $item->quantity);
                    $after = $before - (int) $item->quantity;

                    MedicineStockLog::create([
                        'medicine_id'     => $medicine->id,
                        'user_id'         => $request->user()?->id,
                        'payment_id'      => $payment->id,
                        'type'            => 'out',
                        'quantity_change' => -((int) $item->quantity),
                        'stock_before'    => $before,
                        'stock_after'     => $after,
                        'notes'           => "Penyerahan resep transaksi {$payment->transaction_number}",
                    ]);

                    if ($after <= $lowStockThreshold) {
                        $lowStockMedicines[] = "{$medicine->name} (sisa {$after} {$medicine->unit})";
                    }
                }

                $payment->update([
                    'dispensed_at' => now(),
                ]);

                ActivityLogService::log(
                    'pharmacy.dispense',
                    "Menyerahkan resep obat untuk transaksi {$payment->transaction_number}",
                    $payment,
                    ['items_count' => $examination->prescriptionItems->count()]
                );

                // Notifikasi ke pasien
                $patientToken = $payment->queue?->patient?->user?->fcm_token ?? null;
                if ($patientToken) {
                    SendFcmNotificationJob::dispatch(
                        $patientToken,
                        'Obat Selesai Diserahkan',
                        'Obat Anda telah sukses diserahkan oleh Apoteker. Terima kasih, semoga lekas sembuh!',
                        [
                            'payment_id' => $payment->id,
                            'status' => 'dispensed',
                            'type' => 'prescription_updated',
                        ]
                    )->afterCommit();
                }

                // Low-stock alert ke admin & pharmacist jika ada obat menipis
                if (!empty($lowStockMedicines)) {
                    $staffTokens = User::whereIn('role', ['admin', 'pharmacist'])
                        ->whereNotNull('fcm_token')
                        ->pluck('fcm_token');

                    $alertBody = 'Stok obat menipis: ' . implode(', ', $lowStockMedicines);
                    foreach ($staffTokens as $token) {
                        SendFcmNotificationJob::dispatch(
                            $token,
                            'Peringatan Stok Obat Menipis',
                            $alertBody,
                            ['type' => 'low_stock_alert']
                        )->afterCommit();
                    }
                }

                return $this->successResponse(new PaymentResource($payment), 'Resep obat berhasil diserahkan dan stok obat diperbarui.');
            });
        } catch (Exception $e) {
            return $this->errorResponse('Gagal menyerahkan resep obat: ' . $e->getMessage(), 500);
        }
    }

    public function callPatient(Request $request, $paymentId)
    {
        try {
            $payment = Payment::with(['queue.patient.user'])->findOrFail($paymentId);

            $patientToken = $payment->queue?->patient?->user?->fcm_token ?? null;
            if ($patientToken) {
                SendFcmNotificationJob::dispatch(
                    $patientToken,
                    'Panggilan Loket Apotek',
                    'Obat Anda sudah siap! Silakan menuju loket Apotek Puskesmas untuk mengambil resep obat Anda.',
                    [
                        'payment_id' => $payment->id,
                        'status' => 'ready_for_pickup',
                        'type' => 'pharmacy_call',
                    ]
                );
            }

            return $this->successResponse(null, 'Notifikasi panggilan loket apotek berhasil dikirim ke pasien.');
        } catch (Exception $e) {
            return $this->errorResponse('Gagal memanggil pasien: ' . $e->getMessage(), 500);
        }
    }
}
