<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Doctor;
use App\Models\User;
use App\Services\DoctorService;
use App\Traits\ApiResponse;
use App\Http\Requests\StoreDoctorRequest;
use App\Http\Requests\UpdateDoctorRequest;
use App\Http\Resources\DoctorResource;
use App\Jobs\SendFcmNotificationJob;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Exception;

class DoctorController extends Controller
{
    use ApiResponse;

    protected DoctorService $doctorService;

    public function __construct(DoctorService $doctorService)
    {
        $this->doctorService = $doctorService;
    }

    public function index(Request $request)
    {
        $query = ($request->boolean('only_trashed') && $request->user()?->role === 'admin')
            ? Doctor::onlyTrashed()->with(['user' => fn ($q) => $q->withTrashed(), 'polyclinic'])
            : Doctor::with(['user', 'polyclinic']);

        if ($request->filled('polyclinic_id')) {
            $query->where('polyclinic_id', $request->polyclinic_id);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('specialization', 'like', "%{$search}%")
                  ->orWhereHas('user', function ($u) use ($search) {
                      $u->where('name', 'like', "%{$search}%");
                  });
            });
        }

        return $this->successResponse(DoctorResource::collection($query->get()), 'Daftar dokter berhasil diambil');
    }

    public function show($id)
    {
        try {
            $doctor = Doctor::findOrFail($id);
            $doctor->load(['user', 'polyclinic']);
            return $this->successResponse(new DoctorResource($doctor), 'Detail dokter berhasil diambil');
        } catch (Exception $e) {
            return $this->errorResponse('Data dokter tidak ditemukan', 404);
        }
    }

    public function updateStatus(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'is_online' => 'required|boolean'
        ]);

        if ($validator->fails()) {
            return $this->errorResponse($validator->errors()->first(), 422);
        }

        $doctor = Doctor::where('user_id', $request->user()->id)->first();
        if (!$doctor) {
            return $this->errorResponse('Data dokter tidak ditemukan', 404);
        }

        $this->doctorService->updateStatus($doctor, $request->is_online);

        if (!$request->is_online) {
            $admins = User::where('role', 'admin')->whereNotNull('fcm_token')->get();
            foreach ($admins as $admin) {
                SendFcmNotificationJob::dispatch(
                    $admin->fcm_token,
                    'Dokter Sedang Istirahat',
                    'Dokter ' . $request->user()->name . ' sedang beristirahat. Mohon jangan panggil antrean untuk sementara.',
                    [
                        'type' => 'doctor_status',
                        'doctor_id' => $doctor->id,
                    ]
                );
            }
        }

        $doctor->load(['user', 'polyclinic']);
        return $this->successResponse(new DoctorResource($doctor), 'Status berhasil diperbarui');
    }

    public function store(StoreDoctorRequest $request)
    {
        try {
            $doctor = $this->doctorService->storeDoctor($request->validated());
            $doctor->load(['user', 'polyclinic']);
            return $this->successResponse(new DoctorResource($doctor), 'Dokter berhasil ditambahkan', 201);
        } catch (Exception $e) {
            return $this->errorResponse('Gagal menambahkan dokter: ' . $e->getMessage(), 500);
        }
    }

    public function update(UpdateDoctorRequest $request, $id)
    {
        try {
            $doctor = Doctor::findOrFail($id);
            $updatedDoctor = $this->doctorService->updateDoctor($doctor, $request->validated());
            $updatedDoctor->load(['user', 'polyclinic']);
            return $this->successResponse(new DoctorResource($updatedDoctor), 'Data dokter berhasil diperbarui');
        } catch (Exception $e) {
            $statusCode = $e->getCode() === 422 ? 422 : 404;
            return $this->errorResponse($e->getMessage() ?: 'Gagal memperbarui, data dokter tidak ditemukan', $statusCode);
        }
    }

    public function destroy($id)
    {
        try {
            $doctor = Doctor::findOrFail($id);
            $this->doctorService->deleteDoctor($doctor);
            return $this->successResponse(null, 'Dokter dan akun berhasil dihapus');
        } catch (Exception $e) {
            $statusCode = $e->getCode() === 422 ? 422 : 404;
            return $this->errorResponse($e->getMessage() ?: 'Gagal menghapus, data dokter tidak ditemukan', $statusCode);
        }
    }

    public function restore($id)
    {
        try {
            $this->doctorService->restoreDoctor($id);
            return $this->successResponse(null, 'Data dokter berhasil dikembalikan');
        } catch (Exception $e) {
            return $this->errorResponse('Gagal mengembalikan, data tidak ditemukan', 404);
        }
    }
}