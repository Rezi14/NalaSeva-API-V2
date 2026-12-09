<?php

use App\Jobs\SendFcmNotificationJob;
use App\Models\Payment;
use App\Models\Queue;
use App\Models\Setting;
use Carbon\Carbon;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('queues:cancel-no-show', function () {
    $now = Carbon::now();
    $today = Carbon::today()->toDateString();

    $noShowQueues = Queue::where('date', $today)
        ->whereIn('status', ['booked', 'waiting'])
        ->whereNotNull('estimated_service_time')
        ->get();

    $cancelledCount = 0;
    $affectedPolyclinicIds = [];

    foreach ($noShowQueues as $queue) {
        $estimatedTime = strlen($queue->estimated_service_time) > 5
            ? Carbon::createFromFormat('H:i:s', $queue->estimated_service_time)
            : Carbon::createFromFormat('H:i', $queue->estimated_service_time);

        $diff = $now->diffInMinutes($estimatedTime, false);

        if (($queue->status === 'booked' && $diff < -30) || ($queue->status === 'waiting' && $diff < -120)) {
            $queue->update(['status' => 'cancelled']);
            $affectedPolyclinicIds[$queue->polyclinic_id] = true;
            $cancelledCount++;
        }
    }

    // Recalculate estimasi waktu tunggu untuk setiap poliklinik yang terdampak
    foreach (array_keys($affectedPolyclinicIds) as $polyclinicId) {
        Queue::recalculateEstimatedTimes((int) $polyclinicId, $today);
    }

    $this->info("Berhasil membatalkan {$cancelledCount} antrean no-show.");
})->purpose('Auto-cancel bookings where patient is no-show after 30 mins (booked) or 2 hours (waiting) from their estimated time');

Schedule::command('queues:cancel-no-show')->everyFiveMinutes();

Artisan::command('payments:auto-expire', function () {
    $expiryHours = (int) Setting::getValue('payment_expiry_hours', 24);
    $cutoff = Carbon::now()->subHours($expiryHours);

    $expiredPayments = Payment::with('queue.patient.user')
        ->where('status', 'pending')
        ->where('created_at', '<', $cutoff)
        ->get();

    $expiredCount = 0;
    foreach ($expiredPayments as $payment) {
        $payment->update(['status' => 'failed']);

        $patientToken = $payment->queue?->patient?->user?->fcm_token ?? null;
        if ($patientToken) {
            try {
                SendFcmNotificationJob::dispatch(
                    $patientToken,
                    'Tagihan Kadaluwarsa',
                    "Tagihan Anda dengan nomor transaksi {$payment->transaction_number} telah otomatis dibatalkan karena tidak dibayar dalam waktu {$expiryHours} jam.",
                    [
                        'payment_id' => $payment->id,
                        'status'     => 'failed',
                        'type'       => 'payment_updated',
                    ]
                );
            } catch (\Throwable $e) {
                Log::error('FCM Auto Expire Notification Error: ' . $e->getMessage(), [
                    'payment_id' => $payment->id,
                ]);
            }
        }
        $expiredCount++;
    }

    $this->info("Berhasil membatalkan {$expiredCount} tagihan tertunggak (kedaluwarsa).");
})->purpose('Auto-cancel pending payments older than configured expiry hours (default 24 hours)');

Schedule::command('payments:auto-expire')->everyFiveMinutes();
