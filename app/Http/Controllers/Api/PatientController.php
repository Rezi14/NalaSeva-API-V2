<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Patient;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Exception;

class PatientController extends Controller
{
    use ApiResponse;

    public function index(Request $request) {
        $user = $request->user();
        $query = ($request->boolean('only_trashed') && $user?->role === 'admin')
            ? Patient::onlyTrashed()->with(['user' => fn ($q) => $q->withTrashed()])
            : Patient::with('user');

        if ($user->role === 'patient') {
            $query->where('user_id', $user->id);
            return $this->successResponse($query->get(), 'Data profil Anda berhasil diambil');
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->whereHas('user', function ($u) use ($search) {
                $u->where('name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('national_id', 'like', "%{$search}%");
            });
        }

        if ($request->has('page') || $request->has('per_page') || $request->has('paginate')) {
            $limit = (int) $request->input('per_page', 20);
            $paginator = $query->paginate($limit);
            return $this->paginatedResponse($paginator, null, 'Daftar pasien berhasil diambil');
        }

        return $this->successResponse($query->get(), 'Daftar pasien berhasil diambil');
    }

    public function store(Request $request) {
        $validator = Validator::make($request->all(), [
            'name'           => 'required|string|max:255',
            'email'          => 'required|email|unique:users,email',
            'password'       => 'required|string|min:6',
            'national_id'    => ['required', 'digits:16', Rule::unique('users')->whereNull('deleted_at')],
            'gender'         => 'required|string|in:Laki-laki,Perempuan',
            'birth_date'     => 'required|date_format:Y-m-d',
            'phone'          => 'required|string|max:20',
            'address'        => 'required|string|max:255',
        ]);

        if ($validator->fails()) {
            return $this->errorResponse($validator->errors()->first(), 422);
        }

        try {
            return \DB::transaction(function() use ($request) {
                // 1. Create User
                $user = \App\Models\User::create([
                    'name' => $request->name,
                    'email' => $request->email,
                    'password' => \Hash::make($request->password),
                    'role' => 'patient',
                    'phone' => $request->phone,
                    'address' => $request->address,
                    'national_id' => $request->national_id,
                    'gender' => $request->gender,
                    'birth_date' => $request->birth_date,
                ]);

                // 2. Create Patient
                $patient = Patient::create([
                    'user_id' => $user->id,
                ]);

                return $this->successResponse($patient->load('user'), 'Pasien berhasil didaftarkan', 201);
            });
        } catch (Exception $e) {
            return $this->errorResponse('Gagal menambahkan pasien: ' . $e->getMessage(), 500);
        }
    }

    public function show(Request $request, $id) {
        try {
            $patient = Patient::getById($id);
            $user = $request->user();
            
            if ($user->role === 'patient' && $patient->user_id !== $user->id) {
                return $this->errorResponse('Akses ditolak. Anda hanya dapat melihat profil Anda sendiri.', 403);
            }
            
            return $this->successResponse($patient, 'Detail pasien ditemukan');
        } catch (Exception $e) {
            return $this->errorResponse('Data pasien tidak ditemukan', 404);
        }
    }

    public function update(Request $request, $id) {
        try {
            $patient = Patient::findOrFail($id);
            $user = $request->user();
            
            // Whitelist otorisasi: hanya admin atau pasien pemilik akun yang boleh mengubah profil
            if ($user->role !== 'admin') {
                if ($user->role !== 'patient' || $patient->user_id !== $user->id) {
                    return $this->errorResponse('Akses ditolak. Anda tidak memiliki wewenang untuk mengubah profil pasien ini.', 403);
                }
            }

            $validator = Validator::make($request->all(), [
                'name'                  => 'sometimes|required|string|max:255',
                'full_name'             => 'sometimes|required|string|max:255',
                'phone'                 => 'sometimes|required|string|max:20',
                'phone_number'          => 'sometimes|required|string|max:20',
                'gender'                => 'sometimes|required|string|in:Laki-laki,Perempuan',
                'birth_date'            => 'sometimes|required|date_format:Y-m-d',
                'address'               => 'sometimes|required|string|max:255',
                'national_id'           => ['sometimes', 'required', 'digits:16', Rule::unique('users')->ignore($patient->user_id)->whereNull('deleted_at')],
                'email'                 => ['sometimes', 'required', 'email', Rule::unique('users')->ignore($patient->user_id)->whereNull('deleted_at')],
            ]);

            if ($validator->fails()) {
                return $this->errorResponse(implode(', ', $validator->errors()->all()), 422);
            }

            $validatedData = $validator->validated();

            return \Illuminate\Support\Facades\DB::transaction(function () use ($patient, $validatedData, $user) {
                // Update tabel Users jika ada perubahan profil
                $userData = [];
                if (isset($validatedData['name'])) {
                    $userData['name'] = $validatedData['name'];
                } elseif (isset($validatedData['full_name'])) {
                    $userData['name'] = $validatedData['full_name'];
                }
                
                if (isset($validatedData['email'])) {
                    $userData['email'] = $validatedData['email'];
                }
                
                if (isset($validatedData['phone'])) {
                    $userData['phone'] = $validatedData['phone'];
                } elseif (isset($validatedData['phone_number'])) {
                    $userData['phone'] = $validatedData['phone_number'];
                }
                
                if (isset($validatedData['gender'])) {
                    $userData['gender'] = $validatedData['gender'];
                }
                
                if (isset($validatedData['birth_date'])) {
                    $userData['birth_date'] = $validatedData['birth_date'];
                }
                
                if (isset($validatedData['address'])) {
                    $userData['address'] = $validatedData['address'];
                }
                
                if (isset($validatedData['national_id'])) {
                    if ($user->role === 'admin' || empty($patient->user?->national_id)) {
                        $userData['national_id'] = $validatedData['national_id'];
                    }
                }

                if (!empty($userData)) {
                    $patient->user()->update($userData);
                }

                return $this->successResponse($patient->load('user'), 'Profil berhasil diperbarui');
            });
        } catch (Exception $e) {
            return $this->errorResponse('Gagal memperbarui: ' . $e->getMessage(), 404);
        }
    }

    public function destroy($id) {
        try {
            Patient::softDeleteData($id);
            return $this->successResponse(null, 'Pasien berhasil dihapus');
        } catch (Exception $e) {
            return $this->errorResponse('Gagal menghapus, data pasien tidak ditemukan', 404);
        }
    }

    public function restore($id) {
        try {
            Patient::restoreData($id);
            return $this->successResponse(null, 'Data pasien berhasil dikembalikan');
        } catch (Exception $e) {
            return $this->errorResponse('Gagal mengembalikan, data tidak ditemukan di tempat sampah', 404);
        }
    }
}