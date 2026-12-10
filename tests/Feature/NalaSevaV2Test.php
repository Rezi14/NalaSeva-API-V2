<?php

namespace Tests\Feature;

use App\Jobs\SendFcmNotificationJob;
use App\Mail\PasswordResetOtpMail;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use App\Models\Medicine;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\Polyclinic;
use App\Models\Queue;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue as QueueFacade;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NalaSevaV2Test extends TestCase
{
    use RefreshDatabase;

    private function createUserWithRole(string $role, array $overrides = []): User
    {
        return User::create(array_merge([
            'name'        => ucfirst($role) . ' Test',
            'email'       => $role . '_' . uniqid() . '@example.com',
            'password'    => Hash::make('password123'),
            'role'        => $role,
            'phone'       => '081234567890',
            'address'     => 'Jl. Kesehatan No. 1',
            'national_id' => (string) random_int(1000000000000000, 9999999999999999),
            'gender'      => 'Laki-laki',
            'birth_date'  => '1995-01-01',
            'fcm_token'   => 'fake-fcm-token-' . uniqid(),
        ], $overrides));
    }

    public function test_exception_handler_returns_proper_http_status_codes(): void
    {
        // Unauthenticated -> 401 (bukan 500)
        $this->getJson('/api/auth/profile')
            ->assertStatus(401)
            ->assertJsonPath('status', 'error');

        // Unknown route -> 404
        $this->getJson('/api/non-existent-endpoint')
            ->assertStatus(404)
            ->assertJsonPath('status', 'error');

        // Validation error via $request->validate() -> 422 dengan errors
        $admin = $this->createUserWithRole('admin');
        Sanctum::actingAs($admin);

        $this->postJson('/api/medicines', ['name' => ''])
            ->assertStatus(422)
            ->assertJsonPath('status', 'error')
            ->assertJsonStructure(['status', 'message', 'errors']);
    }

    public function test_register_accepts_phone_and_otp_reset_sends_email_with_hashed_otp(): void
    {
        Mail::fake();

        $registerRes = $this->postJson('/api/auth/register', [
            'name'        => 'Budi Santoso',
            'email'       => 'budi@example.com',
            'password'    => 'password123',
            'national_id' => '1571010101950001',
            'phone'       => '081234567899',
            'gender'      => 'Laki-laki',
            'birth_date'  => '1995-01-01',
            'address'     => 'Jl. Merdeka No. 10',
        ]);

        $registerRes->assertStatus(201)
            ->assertJsonPath('status', 'success')
            ->assertJsonStructure(['data' => ['user', 'access_token', 'token_type']]);

        // Request OTP
        $otpRes = $this->postJson('/api/auth/forgot-password/otp', [
            'email'       => 'budi@example.com',
            'national_id' => '1571010101950001',
        ]);

        $otpRes->assertStatus(200);
        $plainOtp = $otpRes->json('data.otp_code_testing');
        $this->assertNotEmpty($plainOtp);

        // Pastikan email terkirim
        Mail::assertSent(PasswordResetOtpMail::class, function ($mail) use ($plainOtp) {
            return $mail->hasTo('budi@example.com') && $mail->otpCode === $plainOtp;
        });

        // Pastikan OTP disimpan dalam bentuk hash (bukan plaintext)
        $storedOtp = DB::table('password_reset_otps')->where('email', 'budi@example.com')->value('otp_code');
        $this->assertNotEquals($plainOtp, $storedOtp);
        $this->assertTrue(Hash::check($plainOtp, $storedOtp));

        // Reset password dengan OTP
        $this->postJson('/api/auth/forgot-password', [
            'email'        => 'budi@example.com',
            'national_id'  => '1571010101950001',
            'otp_code'     => $plainOtp,
            'new_password' => 'newpassword123',
        ])->assertStatus(200);

        // Login dengan password baru berhasil
        $this->postJson('/api/auth/login', [
            'email'    => 'budi@example.com',
            'password' => 'newpassword123',
        ])->assertStatus(200);
    }

    public function test_pharmacist_cannot_update_patient_and_patient_cannot_overwrite_nik(): void
    {
        $patientUser = $this->createUserWithRole('patient', ['national_id' => '1571010101900001']);
        $patient = Patient::create(['user_id' => $patientUser->id]);
        $pharmacist = $this->createUserWithRole('pharmacist');

        // Pharmacist diblokir 403 saat mencoba update pasien
        Sanctum::actingAs($pharmacist);
        $this->putJson("/api/patients/{$patient->id}", ['name' => 'Diubah Apoteker'])
            ->assertStatus(403);

        // Pasien boleh ubah nama sendiri, tapi tidak boleh menimpa NIK yang sudah terisi
        Sanctum::actingAs($patientUser);
        $this->putJson("/api/patients/{$patient->id}", [
            'name'        => 'Nama Baru Pasien',
            'national_id' => '9999999999999999',
        ])->assertStatus(200);

        $patientUser->refresh();
        $this->assertEquals('Nama Baru Pasien', $patientUser->name);
        $this->assertEquals('1571010101900001', $patientUser->national_id);
    }

    public function test_payment_proof_image_requires_auth_and_ownership(): void
    {
        $poly = Polyclinic::create(['code' => 'UMM', 'name' => 'Poli Umum']);
        $docUser = $this->createUserWithRole('doctor');
        $doctor = Doctor::create([
            'user_id'        => $docUser->id,
            'polyclinic_id'  => $poly->id,
            'specialization' => 'Umum',
            'license_number' => 'SIP-001',
            'is_online'      => true,
        ]);
        $schedule = DoctorSchedule::create([
            'doctor_id'   => $doctor->id,
            'day_of_week' => 'Senin',
            'start_time'  => '08:00',
            'end_time'    => '16:00',
        ]);
        $ownerUser = $this->createUserWithRole('patient');
        $ownerPatient = Patient::create(['user_id' => $ownerUser->id]);
        $otherPatientUser = $this->createUserWithRole('patient');
        Patient::create(['user_id' => $otherPatientUser->id]);

        $queue = Queue::create([
            'patient_id'         => $ownerPatient->id,
            'polyclinic_id'      => $poly->id,
            'doctor_id'          => $doctor->id,
            'doctor_schedule_id' => $schedule->id,
            'queue_number'       => 'UMM-001',
            'date'               => now()->toDateString(),
            'status'             => 'completed',
        ]);

        $pixelPng = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
        $payment = Payment::create([
            'queue_id'           => $queue->id,
            'transaction_number' => 'NS-PAY-TEST-001',
            'registration_fee'   => 10000,
            'medicine_fee'       => 0,
            'total_amount'       => 10000,
            'payment_method'     => 'transfer_bank',
            'payment_proof'      => $pixelPng,
            'status'             => 'waiting_verification',
        ]);

        // Tanpa token -> 401
        $this->getJson("/api/payments/{$payment->id}/proof-image")->assertStatus(401);

        // Pasien lain -> 403
        Sanctum::actingAs($otherPatientUser);
        $this->getJson("/api/payments/{$payment->id}/proof-image")->assertStatus(403);

        // Pemilik -> 200 image/png
        Sanctum::actingAs($ownerUser);
        $this->get("/api/payments/{$payment->id}/proof-image")
            ->assertStatus(200)
            ->assertHeader('Content-Type', 'image/png');
    }

    public function test_pagination_metadata_and_end_to_end_examination_payment_pharmacy_flow(): void
    {
        QueueFacade::fake();

        $admin = $this->createUserWithRole('admin');
        $pharmacist = $this->createUserWithRole('pharmacist');
        $poly = Polyclinic::create(['code' => 'UMM', 'name' => 'Poli Umum']);
        $docUser = $this->createUserWithRole('doctor');
        $doctor = Doctor::create([
            'user_id'        => $docUser->id,
            'polyclinic_id'  => $poly->id,
            'specialization' => 'Umum',
            'license_number' => 'SIP-002',
            'is_online'      => true,
        ]);
        $schedule = DoctorSchedule::create([
            'doctor_id'   => $doctor->id,
            'day_of_week' => 'Senin',
            'start_time'  => '08:00',
            'end_time'    => '16:00',
        ]);
        $patientUser = $this->createUserWithRole('patient');
        $patient = Patient::create(['user_id' => $patientUser->id]);

        $med1 = Medicine::create(['name' => 'Paracetamol 500mg', 'stock' => 5, 'unit' => 'Strip', 'price' => 5000]);
        $med2 = Medicine::create(['name' => 'Amoxicillin 500mg', 'stock' => 10, 'unit' => 'Strip', 'price' => 8000]);

        // Uji pagination metadata pada medicines
        Sanctum::actingAs($admin);
        $this->getJson('/api/medicines?page=1&per_page=1')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.last_page', 2);

        $queue = Queue::create([
            'patient_id'         => $patient->id,
            'polyclinic_id'      => $poly->id,
            'doctor_id'          => $doctor->id,
            'doctor_schedule_id' => $schedule->id,
            'queue_number'       => 'UMM-001',
            'date'               => now()->toDateString(),
            'status'             => 'examining',
        ]);

        // Dokter membuat resep dengan stok kurang -> 422
        Sanctum::actingAs($docUser);
        $this->postJson('/api/examinations', [
            'queue_id'           => $queue->id,
            'complaint'          => 'Demam',
            'diagnosis'          => 'ISPA',
            'treatment'          => 'Istirahat',
            'prescription_items' => [
                ['medicine_id' => $med1->id, 'quantity' => 99, 'instruction' => '3x1'],
            ],
        ])->assertStatus(422);

        // Dokter membuat resep dengan stok cukup -> 201 + tagihan pending + FCM job dispatched
        $examRes = $this->postJson('/api/examinations', [
            'queue_id'           => $queue->id,
            'complaint'          => 'Demam',
            'diagnosis'          => 'ISPA',
            'treatment'          => 'Istirahat',
            'prescription_items' => [
                ['medicine_id' => $med1->id, 'quantity' => 2, 'instruction' => '3x1'],
            ],
        ])->assertStatus(201);

        $examId = $examRes->json('data.id');
        $payment = Payment::where('examination_id', $examId)->firstOrFail();
        $this->assertEquals(10000, (float) $payment->medicine_fee);

        // Update resep saat pembayaran masih pending -> hitung ulang medicine_fee
        $this->putJson("/api/examinations/{$examId}", [
            'prescription_items' => [
                ['medicine_id' => $med1->id, 'quantity' => 1, 'instruction' => '3x1'],
                ['medicine_id' => $med2->id, 'quantity' => 2, 'instruction' => '2x1'],
            ],
        ])->assertStatus(200);

        $payment->refresh();
        $this->assertEquals(21000, (float) $payment->medicine_fee);

        // Admin cash-pay -> status paid
        Sanctum::actingAs($admin);
        $this->postJson("/api/payments/{$payment->id}/cash-pay")->assertStatus(200);

        // Pharmacist dispense -> stok berkurang akurat
        Sanctum::actingAs($pharmacist);
        $this->postJson("/api/pharmacy/queues/{$payment->id}/dispense")->assertStatus(200);

        $med1->refresh();
        $med2->refresh();
        $this->assertEquals(4, $med1->stock);
        $this->assertEquals(8, $med2->stock);

        QueueFacade::assertPushed(SendFcmNotificationJob::class);
    }

    public function test_scheduler_commands_cancel_no_show_and_auto_expire_payments(): void
    {
        QueueFacade::fake();

        $poly = Polyclinic::create(['code' => 'UMM', 'name' => 'Poli Umum']);
        $docUser = $this->createUserWithRole('doctor');
        $doctor = Doctor::create([
            'user_id'        => $docUser->id,
            'polyclinic_id'  => $poly->id,
            'specialization' => 'Umum',
            'license_number' => 'SIP-003',
            'is_online'      => true,
        ]);
        $schedule = DoctorSchedule::create([
            'doctor_id'   => $doctor->id,
            'day_of_week' => 'Senin',
            'start_time'  => '00:00',
            'end_time'    => '23:59',
        ]);
        $patientUser = $this->createUserWithRole('patient');
        $patient = Patient::create(['user_id' => $patientUser->id]);

        // Payment pending > 24 jam lalu
        $queue = Queue::create([
            'patient_id'             => $patient->id,
            'polyclinic_id'          => $poly->id,
            'doctor_id'              => $doctor->id,
            'doctor_schedule_id'     => $schedule->id,
            'queue_number'           => 'UMM-001',
            'date'                   => now()->toDateString(),
            'status'                 => 'completed',
        ]);

        $payment = Payment::create([
            'queue_id'           => $queue->id,
            'transaction_number' => 'NS-PAY-OLD-001',
            'registration_fee'   => 10000,
            'medicine_fee'       => 0,
            'total_amount'       => 10000,
            'payment_method'     => 'transfer_bank',
            'status'             => 'pending',
        ]);
        DB::table('payments')->where('id', $payment->id)->update([
            'created_at' => now()->subHours(25),
        ]);

        $this->artisan('payments:auto-expire')->assertSuccessful();
        $this->assertEquals('failed', $payment->fresh()->status);
        QueueFacade::assertPushed(SendFcmNotificationJob::class);

        $this->artisan('queues:cancel-no-show')->assertSuccessful();
    }

    public function test_only_trashed_query_works_for_authorized_roles_and_restores(): void
    {
        $admin = $this->createUserWithRole('admin');
        $patient = $this->createUserWithRole('patient');
        $poly = Polyclinic::create(['code' => 'MATA', 'name' => 'Poli Mata']);
        $poly->delete();

        // Patient tidak bisa melihat trashed
        Sanctum::actingAs($patient);
        $this->getJson('/api/polyclinics?only_trashed=1')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');

        // Admin bisa melihat trashed dan restore
        Sanctum::actingAs($admin);
        $this->getJson('/api/polyclinics?only_trashed=1')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        $this->postJson("/api/polyclinics/{$poly->id}/restore")->assertStatus(200);
        $this->assertNull($poly->fresh()->deleted_at);
    }
}
