<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreExaminationRequest;
use App\Http\Requests\UpdateExaminationRequest;
use App\Http\Resources\ExaminationResource;
use App\Jobs\SendFcmNotificationJob;
use App\Models\Doctor;
use App\Models\Examination;
use App\Models\Medicine;
use App\Models\Payment;
use App\Models\PrescriptionItem;
use App\Models\Queue;
use App\Models\Setting;
use App\Services\ActivityLogService;
use App\Traits\ApiResponse;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ExaminationController extends Controller
{
    use ApiResponse;

    public function index(Request $request)
    {
        $query = ($request->boolean('only_trashed') && $request->user()?->role === 'admin')
            ? Examination::onlyTrashed()->with(['queue.polyclinic', 'queue.patient.user', 'doctor.user', 'payment', 'prescriptionItems.medicine'])
            : Examination::with(['queue.polyclinic', 'queue.patient.user', 'doctor.user', 'payment', 'prescriptionItems.medicine']);
        $user = $request->user();

        if ($user->role === 'patient') {
            $query->whereHas('queue.patient', function ($p) use ($user) {
                $p->where('user_id', $user->id);
            });
        } elseif ($user->role === 'doctor') {
            $doctor = Doctor::where('user_id', $user->id)->first();
            if ($doctor) {
                $query->whereHas('queue', function ($q) use ($doctor) {
                    $q->where('polyclinic_id', $doctor->polyclinic_id);
                });
            } else {
                $query->whereRaw('1 = 0');
            }

            if ($request->filled('patient_user_id')) {
                $query->whereHas('queue.patient', function ($p) use ($request) {
                    $p->where('user_id', $request->patient_user_id);
                });
            }
        } elseif ($request->filled('patient_user_id')) {
            $query->whereHas('queue.patient', function ($p) use ($request) {
                $p->where('user_id', $request->patient_user_id);
            });
        }

        if ($request->has('page') || $request->has('per_page') || $request->has('paginate')) {
            $limit = (int) $request->input('per_page', 20);
            $paginator = $query->paginate($limit);
            return $this->paginatedResponse(
                $paginator,
                ExaminationResource::collection($paginator),
                'Daftar rekam medis berhasil diambil'
            );
        }

        return $this->successResponse(ExaminationResource::collection($query->get()), 'Daftar rekam medis berhasil diambil');
    }

    public function store(StoreExaminationRequest $request)
    {
        $user = $request->user();
        $queue = Queue::with('patient.user')->findOrFail($request->queue_id);

        // Role check: doctor harus cocok dengan tiket antrean; admin menggunakan dokter yang ditugaskan pada antrean
        if ($user->role === 'doctor') {
            $doctor = Doctor::where('user_id', $user->id)->first();
            if (!$doctor) {
                return $this->errorResponse('Akses ditolak. Anda bukan dokter terdaftar.', 403);
            }
            if ($queue->doctor_id !== $doctor->id) {
                return $this->errorResponse('Akses ditolak. Dokter yang login tidak cocok dengan dokter pada tiket antrean.', 403);
            }
            $doctorId = $doctor->id;
        } elseif ($user->role === 'admin') {
            $doctorId = $queue->doctor_id;
        } else {
            return $this->errorResponse('Akses ditolak.', 403);
        }

        if ($queue->status !== 'examining') {
            return $this->errorResponse('Pasien belum dipanggil / antrean tidak dalam status pemeriksaan', 400);
        }

        if (Examination::where('queue_id', $request->queue_id)->exists()) {
            return $this->errorResponse('Rekam medis sudah tersedia untuk antrean ini. Tidak dapat membuat duplikat.', 422);
        }

        try {
            return DB::transaction(function () use ($request, $queue, $doctorId) {
                $validated = $request->validated();
                $validated['doctor_id'] = $doctorId;

                // Validasi ketersediaan stok obat sebelum membuat resep
                $prescriptionItems = $request->input('prescription_items', []);
                $medicinesMap = [];
                foreach ($prescriptionItems as $item) {
                    $medicine = Medicine::findOrFail($item['medicine_id']);
                    if ($medicine->stock < $item['quantity']) {
                        throw new Exception("Stok obat '{$medicine->name}' tidak mencukupi. Sisa stok: {$medicine->stock}.", 422);
                    }
                    $medicinesMap[$item['medicine_id']] = $medicine;
                }

                $data = Examination::storeData($validated);

                $medicineFee = 0.00;
                foreach ($prescriptionItems as $item) {
                    $medicine = $medicinesMap[$item['medicine_id']];
                    $price = $medicine->price;

                    PrescriptionItem::create([
                        'examination_id' => $data->id,
                        'medicine_id' => $item['medicine_id'],
                        'quantity' => $item['quantity'],
                        'instruction' => $item['instruction'],
                        'price' => $price,
                    ]);

                    $medicineFee += $price * $item['quantity'];
                }

                $queue->update(['status' => 'completed']);

                $regFee = (float) Setting::getValue('registration_fee', 10000.00);
                $totalAmount = $regFee + $medicineFee;
                $txNumber = 'NS-PAY-' . date('Ymd') . '-' . strtoupper(Str::random(6));

                $payment = Payment::create([
                    'queue_id' => $queue->id,
                    'examination_id' => $data->id,
                    'transaction_number' => $txNumber,
                    'registration_fee' => $regFee,
                    'medicine_fee' => $medicineFee,
                    'total_amount' => $totalAmount,
                    'payment_method' => 'transfer_bank',
                    'status' => 'pending',
                ]);

                $patientToken = $queue->patient?->user?->fcm_token ?? null;
                if ($patientToken) {
                    SendFcmNotificationJob::dispatch(
                        $patientToken,
                        'Tagihan Baru Diterbitkan',
                        'Pemeriksaan selesai. Silakan lakukan pembayaran sebesar Rp' . number_format($totalAmount, 0, ',', '.') . ' untuk mengambil obat.',
                        [
                            'payment_id' => $payment->id,
                            'status' => 'pending',
                            'type' => 'payment_updated',
                        ]
                    )->afterCommit();
                }

                $data->load(['queue.polyclinic', 'queue.patient.user', 'doctor.user', 'payment', 'prescriptionItems.medicine']);
                return $this->successResponse(new ExaminationResource($data), 'Data pemeriksaan dan tagihan pembayaran berhasil disimpan', 201);
            });
        } catch (Exception $e) {
            $statusCode = in_array($e->getCode(), [400, 403, 404, 422]) ? $e->getCode() : 500;
            return $this->errorResponse($statusCode === 500 ? 'Gagal menyimpan rekam medis: ' . $e->getMessage() : $e->getMessage(), $statusCode);
        }
    }

    public function show(Request $request, $id)
    {
        try {
            $examination = Examination::getById($id);

            $user = $request->user();
            if ($user->role === 'patient') {
                if ($examination->queue->patient->user_id !== $user->id) {
                    return $this->errorResponse('Akses ditolak. Rekam medis ini bukan milik Anda.', 403);
                }
            } elseif ($user->role === 'doctor') {
                $doctor = Doctor::where('user_id', $user->id)->first();
                if (!$doctor || $examination->queue->polyclinic_id !== $doctor->polyclinic_id) {
                    return $this->errorResponse('Akses ditolak. Rekam medis ini tidak berada di poliklinik Anda.', 403);
                }
            }

            return $this->successResponse(new ExaminationResource($examination), 'Detail rekam medis ditemukan');
        } catch (Exception $e) {
            return $this->errorResponse('Data rekam medis tidak ditemukan', 404);
        }
    }

    public function update(UpdateExaminationRequest $request, $id)
    {
        try {
            if ($request->user()->role === 'patient') {
                return $this->errorResponse('Akses ditolak. Pasien tidak diizinkan mengubah rekam medis.', 403);
            }

            $examination = Examination::with('payment')->findOrFail($id);
            if ($request->user()->role === 'doctor') {
                $doctor = Doctor::where('user_id', $request->user()->id)->first();
                if (!$doctor || $examination->doctor_id !== $doctor->id) {
                    return $this->errorResponse('Akses ditolak. Anda hanya diizinkan mengubah rekam medis yang Anda buat sendiri.', 403);
                }
            }

            return DB::transaction(function () use ($request, $examination, $id) {
                $validated = $request->validated();
                unset($validated['prescription_items']);

                if (!empty($validated)) {
                    $examination->update($validated);
                }

                // Izinkan perubahan resep & kalkulasi ulang tagihan selama pembayaran masih pending
                if ($request->has('prescription_items')) {
                    $payment = $examination->payment;
                    if ($payment && $payment->status !== 'pending') {
                        throw new Exception('Resep tidak dapat diubah karena pembayaran sudah diproses atau lunas.', 422);
                    }

                    $prescriptionItems = $request->input('prescription_items', []);
                    $medicinesMap = [];
                    foreach ($prescriptionItems as $item) {
                        $medicine = Medicine::findOrFail($item['medicine_id']);
                        if ($medicine->stock < $item['quantity']) {
                            throw new Exception("Stok obat '{$medicine->name}' tidak mencukupi. Sisa stok: {$medicine->stock}.", 422);
                        }
                        $medicinesMap[$item['medicine_id']] = $medicine;
                    }

                    $examination->prescriptionItems()->delete();

                    $medicineFee = 0.00;
                    foreach ($prescriptionItems as $item) {
                        $medicine = $medicinesMap[$item['medicine_id']];
                        $price = $medicine->price;

                        PrescriptionItem::create([
                            'examination_id' => $examination->id,
                            'medicine_id' => $item['medicine_id'],
                            'quantity' => $item['quantity'],
                            'instruction' => $item['instruction'],
                            'price' => $price,
                        ]);

                        $medicineFee += $price * $item['quantity'];
                    }

                    if ($payment) {
                        $payment->update([
                            'medicine_fee' => $medicineFee,
                            'total_amount' => (float) $payment->registration_fee + $medicineFee,
                        ]);
                    }
                }

                $examination->load(['queue.polyclinic', 'queue.patient.user', 'doctor.user', 'payment', 'prescriptionItems.medicine']);
                return $this->successResponse(new ExaminationResource($examination), 'Data rekam medis berhasil diperbarui');
            });
        } catch (Exception $e) {
            $statusCode = in_array($e->getCode(), [400, 403, 404, 422]) ? $e->getCode() : 404;
            return $this->errorResponse($e->getMessage() ?: 'Gagal memperbarui, data pemeriksaan tidak ditemukan', $statusCode);
        }
    }

    public function destroy(Request $request, $id)
    {
        try {
            if ($request->user()->role === 'patient') {
                return $this->errorResponse('Akses ditolak. Pasien tidak diizinkan menghapus rekam medis.', 403);
            }

            $examination = Examination::findOrFail($id);
            if ($request->user()->role === 'doctor') {
                $doctor = Doctor::where('user_id', $request->user()->id)->first();
                if (!$doctor || $examination->doctor_id !== $doctor->id) {
                    return $this->errorResponse('Akses ditolak. Anda hanya diizinkan menghapus rekam medis yang Anda buat sendiri.', 403);
                }
            }

            Examination::softDeleteData($id);
            ActivityLogService::log('examination.delete', "Menghapus rekam medis #{$id}", $examination);
            return $this->successResponse(null, 'Data pemeriksaan berhasil dihapus');
        } catch (Exception $e) {
            return $this->errorResponse('Gagal menghapus, data pemeriksaan tidak ditemukan', 404);
        }
    }

    public function restore($id)
    {
        try {
            Examination::restoreData($id);
            ActivityLogService::log('examination.restore', "Memulihkan rekam medis #{$id}");
            return $this->successResponse(null, 'Data pemeriksaan berhasil dikembalikan');
        } catch (Exception $e) {
            return $this->errorResponse('Gagal mengembalikan, data tidak ditemukan di tempat sampah', 404);
        }
    }
}
