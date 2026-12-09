<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentResource;
use App\Jobs\SendFcmNotificationJob;
use App\Models\Payment;
use App\Services\ActivityLogService;
use App\Services\PaymentGatewayService;
use App\Traits\ApiResponse;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class PaymentController extends Controller
{
    use ApiResponse;

    public function index(Request $request)
    {
        $user = $request->user();
        $query = Payment::with(['queue.polyclinic', 'queue.patient.user', 'examination.prescriptionItems.medicine']);

        if ($user->role === 'patient') {
            $query->whereHas('queue.patient', function ($p) use ($user) {
                $p->where('user_id', $user->id);
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        $query->latest();

        if ($request->has('page') || $request->has('per_page') || $request->has('paginate')) {
            $limit = (int) $request->input('per_page', 20);
            $paginator = $query->paginate($limit);
            return $this->paginatedResponse(
                $paginator,
                PaymentResource::collection($paginator),
                'Daftar pembayaran berhasil diambil'
            );
        }

        return $this->successResponse(PaymentResource::collection($query->get()), 'Daftar pembayaran berhasil diambil');
    }

    public function show(Request $request, $id)
    {
        try {
            $payment = Payment::with(['queue.polyclinic', 'queue.patient.user', 'examination.prescriptionItems.medicine'])
                ->findOrFail($id);

            $user = $request->user();
            if ($user->role === 'patient') {
                if ($payment->queue->patient->user_id !== $user->id) {
                    return $this->errorResponse('Akses ditolak. Tagihan ini bukan milik Anda.', 403);
                }
            }

            return $this->successResponse(new PaymentResource($payment), 'Detail pembayaran ditemukan');
        } catch (Exception $e) {
            return $this->errorResponse('Data pembayaran tidak ditemukan', 404);
        }
    }

    public function uploadProof(Request $request, $id)
    {
        $request->validate([
            'payment_proof' => 'required|image|mimes:jpeg,png,jpg|max:2048',
        ]);

        try {
            $payment = Payment::with('queue.patient')->findOrFail($id);
            $user = $request->user();

            if ($user->role === 'patient') {
                if ($payment->queue->patient->user_id !== $user->id) {
                    return $this->errorResponse('Akses ditolak. Tagihan ini bukan milik Anda.', 403);
                }
            }

            if ($payment->status === 'paid') {
                return $this->errorResponse('Pembayaran sudah lunas.', 400);
            }

            if ($request->hasFile('payment_proof')) {
                $file = $request->file('payment_proof');
                $mimeType = $file->getMimeType();
                $base64Data = base64_encode(file_get_contents($file->getRealPath()));
                $dataUri = "data:{$mimeType};base64,{$base64Data}";

                $payment->update([
                    'payment_proof' => $dataUri,
                    'status' => 'waiting_verification',
                ]);

                return $this->successResponse(new PaymentResource($payment), 'Bukti pembayaran berhasil diunggah, menunggu verifikasi admin.');
            }

            return $this->errorResponse('File bukti pembayaran tidak ditemukan.', 400);
        } catch (Exception $e) {
            return $this->errorResponse('Gagal mengunggah bukti pembayaran: ' . $e->getMessage(), 500);
        }
    }

    public function verify(Request $request, $id)
    {
        $request->validate([
            'status' => 'required|in:paid,failed',
        ]);

        try {
            $payment = Payment::with('queue.patient.user')->findOrFail($id);

            if ($payment->status === 'paid') {
                return $this->errorResponse('Pembayaran sudah lunas sebelumnya.', 400);
            }

            $status = $request->status;
            $updateData = ['status' => $status];

            if ($status === 'paid') {
                $updateData['paid_at'] = now();
            }

            $payment->update($updateData);

            ActivityLogService::log(
                'payment.verify',
                "Memverifikasi pembayaran {$payment->transaction_number} menjadi {$status}",
                $payment,
                ['status' => $status]
            );

            if ($status === 'paid') {
                $patientToken = $payment->queue?->patient?->user?->fcm_token ?? null;
                if ($patientToken) {
                    SendFcmNotificationJob::dispatch(
                        $patientToken,
                        'Pembayaran Terverifikasi Lunas!',
                        'Pembayaran tagihan Anda berhasil terverifikasi. Resep obat Anda telah dikirim ke loket Apotek Puskesmas.',
                        [
                            'payment_id' => $payment->id,
                            'status' => 'paid',
                            'type' => 'payment_updated',
                        ]
                    );
                }
            }

            return $this->successResponse(new PaymentResource($payment), 'Status pembayaran berhasil diverifikasi menjadi ' . $status);
        } catch (Exception $e) {
            return $this->errorResponse('Gagal melakukan verifikasi pembayaran: ' . $e->getMessage(), 500);
        }
    }

    public function cashPay(Request $request, $id)
    {
        try {
            $payment = Payment::with('queue.patient.user')->findOrFail($id);

            if ($payment->status === 'paid') {
                return $this->errorResponse('Pembayaran sudah lunas sebelumnya.', 400);
            }

            $payment->update([
                'status' => 'paid',
                'payment_method' => 'cash',
                'paid_at' => now(),
            ]);

            ActivityLogService::log(
                'payment.cash_pay',
                "Mencatat pembayaran tunai lunas untuk {$payment->transaction_number}",
                $payment,
                ['total_amount' => (float) $payment->total_amount]
            );

            $patientToken = $payment->queue?->patient?->user?->fcm_token ?? null;
            if ($patientToken) {
                SendFcmNotificationJob::dispatch(
                    $patientToken,
                    'Pembayaran Lunas (Tunai)!',
                    'Pembayaran tunai Anda berhasil dicatat lunas. Resep obat Anda telah dikirim ke loket Apotek Puskesmas.',
                    [
                        'payment_id' => $payment->id,
                        'status' => 'paid',
                        'type' => 'payment_updated',
                    ]
                );
            }

            return $this->successResponse(new PaymentResource($payment), 'Pembayaran tunai berhasil dicatat dan lunas.');
        } catch (Exception $e) {
            return $this->errorResponse('Gagal memproses pembayaran tunai: ' . $e->getMessage(), 500);
        }
    }

    public function generateQris(Request $request, $id, PaymentGatewayService $gateway)
    {
        try {
            $payment = Payment::with('queue.patient')->findOrFail($id);
            $user = $request->user();

            if ($user->role === 'patient' && $payment->queue?->patient?->user_id !== $user->id) {
                return $this->errorResponse('Akses ditolak. Tagihan ini bukan milik Anda.', 403);
            }

            if ($payment->status === 'paid') {
                return $this->errorResponse('Pembayaran sudah lunas.', 400);
            }

            $qris = $gateway->createQris($payment);

            $payment->update([
                'payment_method'    => 'qris',
                'gateway_reference' => $qris['gateway_reference'],
                'qris_payload'      => $qris['qris_payload'],
                'qris_expires_at'   => $qris['qris_expires_at'],
            ]);

            ActivityLogService::log(
                'payment.qris_generated',
                "Membuat kode QRIS untuk transaksi {$payment->transaction_number}",
                $payment,
                ['gateway_reference' => $qris['gateway_reference']]
            );

            return $this->successResponse([
                'payment'           => new PaymentResource($payment->fresh()),
                'gateway_reference' => $qris['gateway_reference'],
                'qris_payload'      => $qris['qris_payload'],
                'qris_expires_at'   => $qris['qris_expires_at']->toISOString(),
            ], 'Kode QRIS berhasil dibuat.');
        } catch (Exception $e) {
            $code = in_array($e->getCode(), [400, 403, 404, 502]) ? $e->getCode() : 500;
            return $this->errorResponse('Gagal membuat QRIS: ' . $e->getMessage(), $code);
        }
    }

    public function webhook(Request $request, PaymentGatewayService $gateway)
    {
        $signature = $request->header('X-Callback-Signature');
        if (!$gateway->verifyWebhookSignature($request->getContent(), $signature)) {
            return $this->errorResponse('Signature webhook tidak valid.', 401);
        }

        $validated = $request->validate([
            'transaction_number' => 'required_without:gateway_reference|string',
            'gateway_reference'  => 'required_without:transaction_number|string',
            'status'             => 'required|in:paid,failed',
        ]);

        $payment = Payment::with('queue.patient.user')
            ->when(isset($validated['transaction_number']), fn ($q) => $q->where('transaction_number', $validated['transaction_number']))
            ->when(!isset($validated['transaction_number']) && isset($validated['gateway_reference']), fn ($q) => $q->where('gateway_reference', $validated['gateway_reference']))
            ->first();

        if (!$payment) {
            return $this->errorResponse('Transaksi pembayaran tidak ditemukan.', 404);
        }

        if ($payment->status === 'paid') {
            return $this->successResponse(new PaymentResource($payment), 'Pembayaran sudah berstatus lunas.');
        }

        $updateData = ['status' => $validated['status']];
        if ($validated['status'] === 'paid') {
            $updateData['paid_at'] = now();
        }
        $payment->update($updateData);

        ActivityLogService::log(
            'payment.webhook',
            "Webhook payment gateway memperbarui {$payment->transaction_number} menjadi {$validated['status']}",
            $payment,
            ['status' => $validated['status']]
        );

        if ($validated['status'] === 'paid') {
            $patientToken = $payment->queue?->patient?->user?->fcm_token ?? null;
            if ($patientToken) {
                SendFcmNotificationJob::dispatch(
                    $patientToken,
                    'Pembayaran QRIS Berhasil!',
                    "Pembayaran transaksi {$payment->transaction_number} telah lunas otomatis. Resep obat Anda sedang diproses di Apotek.",
                    [
                        'payment_id' => $payment->id,
                        'status'     => 'paid',
                        'type'       => 'payment_updated',
                    ]
                );
            }
        }

        return $this->successResponse(new PaymentResource($payment->fresh()), 'Webhook pembayaran berhasil diproses.');
    }

    public function getProofImage(Request $request, $id)
    {
        try {
            $payment = Payment::with('queue.patient')->findOrFail($id);
            $user = $request->user();

            // Proteksi privasi: hanya admin, pharmacist, atau pasien pemilik tagihan yang boleh melihat bukti bayar
            if (!in_array($user->role, ['admin', 'pharmacist'])) {
                if ($user->role !== 'patient' || $payment->queue?->patient?->user_id !== $user->id) {
                    return $this->errorResponse('Akses ditolak. Anda tidak berwenang melihat bukti pembayaran ini.', 403);
                }
            }

            if (!$payment->payment_proof) {
                return $this->errorResponse('Bukti pembayaran belum diunggah.', 404);
            }

            if (str_starts_with($payment->payment_proof, 'data:image/')) {
                preg_match('/^data:(image\/\w+);base64,(.+)$/', $payment->payment_proof, $matches);
                if (count($matches) === 3) {
                    $mimeType = $matches[1];
                    $imageData = base64_decode($matches[2]);
                    return response($imageData, 200)->header('Content-Type', $mimeType);
                }
            }

            if (Storage::disk('public')->exists($payment->payment_proof)) {
                $file = Storage::disk('public')->get($payment->payment_proof);
                $mimeType = Storage::disk('public')->mimeType($payment->payment_proof);
                return response($file, 200)->header('Content-Type', $mimeType);
            }

            return $this->errorResponse('File bukti pembayaran tidak dapat diakses.', 404);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return $this->errorResponse('Data pembayaran tidak ditemukan.', 404);
        } catch (Exception $e) {
            return $this->errorResponse('Gagal mengambil bukti pembayaran: ' . $e->getMessage(), 500);
        }
    }
}
