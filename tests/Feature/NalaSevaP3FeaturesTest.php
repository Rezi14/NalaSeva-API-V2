<?php

namespace Tests\Feature;

use App\Jobs\SendFcmNotificationJob;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use App\Models\Examination;
use App\Models\Medicine;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\Polyclinic;
use App\Models\PrescriptionItem;
use App\Models\Queue;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue as QueueFacade;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NalaSevaP3FeaturesTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $role): User
    {
        return User::create([
            'name'        => ucfirst($role) . ' P3',
            'email'       => $role . '_' . uniqid() . '@example.com',
            'password'    => Hash::make('password123'),
            'role'        => $role,
            'phone'       => '081234567890',
            'address'     => 'Jl. Kesehatan No. 1',
            'national_id' => (string) random_int(1000000000000000, 9999999999999999),
            'gender'      => 'Laki-laki',
            'birth_date'  => '1994-05-05',
            'fcm_token'   => 'fcm-' . $role . '-' . uniqid(),
        ]);
    }

    public function test_medicine_stock_logs_restock_low_stock_and_dispense_alert(): void
    {
        QueueFacade::fake();

        $admin = $this->makeUser('admin');
        $pharmacist = $this->makeUser('pharmacist');
        $patientUser = $this->makeUser('patient');
        $patient = Patient::create(['user_id' => $patientUser->id]);
        $poly = Polyclinic::create(['code' => 'UMM', 'name' => 'Poli Umum']);
        $docUser = $this->makeUser('doctor');
        $doctor = Doctor::create([
            'user_id'        => $docUser->id,
            'polyclinic_id'  => $poly->id,
            'specialization' => 'Umum',
            'license_number' => 'SIP-P3-1',
            'is_online'      => true,
        ]);
        $schedule = DoctorSchedule::create([
            'doctor_id'   => $doctor->id,
            'day_of_week' => 'Senin',
            'start_time'  => '08:00',
            'end_time'    => '16:00',
        ]);

        // 1. Create medicine via API -> logs initial stock 'in'
        Sanctum::actingAs($pharmacist);
        $createRes = $this->postJson('/api/medicines', [
            'name'  => 'Cetirizine 10mg',
            'stock' => 5,
            'unit'  => 'Strip',
            'price' => 4000,
        ])->assertStatus(201);
        $medId = $createRes->json('data.id');

        // 2. Restock medicine -> stock 5 -> 12
        $this->postJson("/api/medicines/{$medId}/restock", [
            'quantity' => 7,
            'notes'    => 'Pengadaan rutin',
        ])->assertStatus(200)
          ->assertJsonPath('data.medicine.stock', 12)
          ->assertJsonPath('data.stock_log.type', 'in');

        // 3. Dispense 5 units -> stock becomes 7 (<= default threshold 10) -> triggers low_stock_alert!
        $queue = Queue::create([
            'patient_id'         => $patient->id,
            'polyclinic_id'      => $poly->id,
            'doctor_id'          => $doctor->id,
            'doctor_schedule_id' => $schedule->id,
            'queue_number'       => 'UMM-001',
            'date'               => now()->toDateString(),
            'status'             => 'completed',
        ]);
        $exam = Examination::create([
            'queue_id'  => $queue->id,
            'doctor_id' => $doctor->id,
            'complaint' => 'Alergi',
            'diagnosis' => 'Rhinitis',
            'treatment' => 'Antihistamin',
        ]);
        PrescriptionItem::create([
            'examination_id' => $exam->id,
            'medicine_id'    => $medId,
            'quantity'       => 5,
            'instruction'    => '1x1 malam',
            'price'          => 4000,
        ]);
        $payment = Payment::create([
            'queue_id'           => $queue->id,
            'examination_id'     => $exam->id,
            'transaction_number' => 'NS-PAY-P3-001',
            'registration_fee'   => 10000,
            'medicine_fee'       => 20000,
            'total_amount'       => 30000,
            'payment_method'     => 'cash',
            'status'             => 'paid',
            'paid_at'            => now(),
        ]);

        $this->postJson("/api/pharmacy/queues/{$payment->id}/dispense")->assertStatus(200);

        // Low-stock endpoint lists Cetirizine
        $this->getJson('/api/medicines/low-stock')
            ->assertStatus(200)
            ->assertJsonPath('data.count', 1);

        // Stock logs endpoint shows 3 entries (initial in, restock in, dispense out)
        $this->getJson("/api/medicines/{$medId}/stock-logs")
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 3);

        // Low-stock alert FCM pushed to staff
        QueueFacade::assertPushed(SendFcmNotificationJob::class, function ($job) {
            return ($job->data['type'] ?? null) === 'low_stock_alert';
        });
    }

    public function test_qris_generation_hmac_webhook_and_activity_logs(): void
    {
        QueueFacade::fake();

        $admin = $this->makeUser('admin');
        $patientUser = $this->makeUser('patient');
        $patient = Patient::create(['user_id' => $patientUser->id]);
        $poly = Polyclinic::create(['code' => 'UMM', 'name' => 'Poli Umum']);
        $docUser = $this->makeUser('doctor');
        $doctor = Doctor::create([
            'user_id'        => $docUser->id,
            'polyclinic_id'  => $poly->id,
            'specialization' => 'Umum',
            'license_number' => 'SIP-P3-2',
            'is_online'      => true,
        ]);
        $schedule = DoctorSchedule::create([
            'doctor_id'   => $doctor->id,
            'day_of_week' => 'Senin',
            'start_time'  => '08:00',
            'end_time'    => '16:00',
        ]);
        $queue = Queue::create([
            'patient_id'         => $patient->id,
            'polyclinic_id'      => $poly->id,
            'doctor_id'          => $doctor->id,
            'doctor_schedule_id' => $schedule->id,
            'queue_number'       => 'UMM-002',
            'date'               => now()->toDateString(),
            'status'             => 'completed',
        ]);
        $payment = Payment::create([
            'queue_id'           => $queue->id,
            'transaction_number' => 'NS-PAY-QRIS-001',
            'registration_fee'   => 10000,
            'medicine_fee'       => 0,
            'total_amount'       => 10000,
            'payment_method'     => 'transfer_bank',
            'status'             => 'pending',
        ]);

        // 1. Pasien generate QRIS
        Sanctum::actingAs($patientUser);
        $qrisRes = $this->postJson("/api/payments/{$payment->id}/qris")
            ->assertStatus(200)
            ->assertJsonStructure(['data' => ['gateway_reference', 'qris_payload', 'qris_expires_at']]);

        $this->assertEquals('qris', $payment->fresh()->payment_method);

        // 2. Webhook tanpa signature valid -> 401
        $payload = json_encode([
            'transaction_number' => 'NS-PAY-QRIS-001',
            'status'             => 'paid',
        ]);

        $this->call('POST', '/api/payments/webhook', [], [], [], [
            'CONTENT_TYPE'            => 'application/json',
            'HTTP_ACCEPT'             => 'application/json',
            'HTTP_X_CALLBACK_SIGNATURE' => 'invalid-signature',
        ], $payload)->assertStatus(401);

        // 3. Webhook dengan HMAC-SHA256 valid -> 200 & status paid
        $secret = env('PAYMENT_GATEWAY_WEBHOOK_SECRET', 'nalaseva-dev-webhook-secret');
        $validSignature = hash_hmac('sha256', $payload, $secret);

        $this->call('POST', '/api/payments/webhook', [], [], [], [
            'CONTENT_TYPE'              => 'application/json',
            'HTTP_ACCEPT'               => 'application/json',
            'HTTP_X_CALLBACK_SIGNATURE' => $validSignature,
        ], $payload)->assertStatus(200);

        $this->assertEquals('paid', $payment->fresh()->status);
        $this->assertNotNull($payment->fresh()->paid_at);

        // 4. Activity logs hanya bisa diakses admin
        Sanctum::actingAs($patientUser);
        $this->getJson('/api/activity-logs')->assertStatus(403);

        Sanctum::actingAs($admin);
        $this->getJson('/api/activity-logs?action=payment.webhook')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 1);
    }

    public function test_operational_reports_csv_export_and_interactive_openapi_docs(): void
    {
        $admin = $this->makeUser('admin');
        Sanctum::actingAs($admin);

        // Reports summary
        $this->getJson('/api/reports/summary')
            ->assertStatus(200)
            ->assertJsonStructure([
                'data' => ['period', 'queues', 'by_polyclinic', 'by_doctor', 'payments', 'top_medicines'],
            ]);

        // CSV export
        $this->get('/api/reports/export?type=payments')
            ->assertStatus(200)
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

        // OpenAPI JSON spec & Swagger UI
        $this->getJson('/api/openapi.json')
            ->assertStatus(200)
            ->assertJsonPath('openapi', '3.0.3')
            ->assertJsonPath('info.title', 'NalaSeva API V2');

        $this->get('/docs/api')
            ->assertStatus(200)
            ->assertSee('SwaggerUIBundle', false);
    }
}
