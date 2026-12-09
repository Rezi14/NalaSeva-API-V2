<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\PrescriptionItem;
use App\Models\Queue;
use App\Traits\ApiResponse;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportController extends Controller
{
    use ApiResponse;

    public function summary(Request $request)
    {
        $dateFrom = $request->input('date_from', Carbon::now()->startOfMonth()->toDateString());
        $dateTo = $request->input('date_to', Carbon::now()->toDateString());

        // 1. Rekap Kunjungan / Antrean
        $queueBase = Queue::whereBetween('date', [$dateFrom, $dateTo]);

        $queueSummary = [
            'total'     => (clone $queueBase)->count(),
            'completed' => (clone $queueBase)->where('status', 'completed')->count(),
            'cancelled' => (clone $queueBase)->where('status', 'cancelled')->count(),
            'active'    => (clone $queueBase)->whereIn('status', ['booked', 'waiting', 'examining'])->count(),
            'priority'  => (clone $queueBase)->where('is_priority', true)->count(),
        ];

        $byPolyclinic = Queue::select('polyclinics.id as polyclinic_id', 'polyclinics.name', DB::raw('COUNT(queues.id) as total_visits'))
            ->join('polyclinics', 'polyclinics.id', '=', 'queues.polyclinic_id')
            ->whereBetween('queues.date', [$dateFrom, $dateTo])
            ->groupBy('polyclinics.id', 'polyclinics.name')
            ->orderByDesc('total_visits')
            ->get();

        $byDoctor = Queue::select('doctors.id as doctor_id', 'users.name as doctor_name', DB::raw('COUNT(queues.id) as total_visits'))
            ->join('doctors', 'doctors.id', '=', 'queues.doctor_id')
            ->join('users', 'users.id', '=', 'doctors.user_id')
            ->whereBetween('queues.date', [$dateFrom, $dateTo])
            ->groupBy('doctors.id', 'users.name')
            ->orderByDesc('total_visits')
            ->get();

        // 2. Rekap Pembayaran & Pendapatan
        $paymentBase = Payment::whereDate('created_at', '>=', $dateFrom)
            ->whereDate('created_at', '<=', $dateTo);

        $paidRevenueByMethod = Payment::select('payment_method', DB::raw('COUNT(id) as count'), DB::raw('SUM(total_amount) as total_amount'))
            ->where('status', 'paid')
            ->whereDate('created_at', '>=', $dateFrom)
            ->whereDate('created_at', '<=', $dateTo)
            ->groupBy('payment_method')
            ->get();

        $paymentSummary = [
            'total_revenue' => (float) (clone $paymentBase)->where('status', 'paid')->sum('total_amount'),
            'paid_count'    => (clone $paymentBase)->where('status', 'paid')->count(),
            'pending_count' => (clone $paymentBase)->whereIn('status', ['pending', 'waiting_verification'])->count(),
            'failed_count'  => (clone $paymentBase)->where('status', 'failed')->count(),
            'by_method'     => $paidRevenueByMethod,
        ];

        // 3. Top 10 Obat Paling Sering Diresepkan
        $topMedicines = PrescriptionItem::select(
            'medicines.id as medicine_id',
            'medicines.name',
            'medicines.unit',
            DB::raw('SUM(prescription_items.quantity) as total_quantity'),
            DB::raw('SUM(prescription_items.quantity * prescription_items.price) as total_value')
        )
            ->join('medicines', 'medicines.id', '=', 'prescription_items.medicine_id')
            ->whereDate('prescription_items.created_at', '>=', $dateFrom)
            ->whereDate('prescription_items.created_at', '<=', $dateTo)
            ->groupBy('medicines.id', 'medicines.name', 'medicines.unit')
            ->orderByDesc('total_quantity')
            ->limit(10)
            ->get();

        return $this->successResponse([
            'period'        => ['date_from' => $dateFrom, 'date_to' => $dateTo],
            'queues'        => $queueSummary,
            'by_polyclinic' => $byPolyclinic,
            'by_doctor'     => $byDoctor,
            'payments'      => $paymentSummary,
            'top_medicines' => $topMedicines,
        ], 'Laporan rekap operasional berhasil diambil');
    }

    public function export(Request $request)
    {
        $request->validate([
            'type'      => 'required|in:queues,payments,medicines',
            'date_from' => 'nullable|date',
            'date_to'   => 'nullable|date',
        ]);

        $type = $request->input('type');
        $dateFrom = $request->input('date_from', Carbon::now()->startOfMonth()->toDateString());
        $dateTo = $request->input('date_to', Carbon::now()->toDateString());
        $filename = "nalaseva-{$type}-{$dateFrom}-to-{$dateTo}.csv";

        $rows = [];
        if ($type === 'queues') {
            $rows[] = ['ID', 'No Antrean', 'Tanggal', 'Pasien', 'Poliklinik', 'Dokter', 'Prioritas', 'Status'];
            $queues = Queue::with(['patient.user', 'polyclinic', 'doctor.user'])
                ->whereBetween('date', [$dateFrom, $dateTo])
                ->orderBy('date')
                ->get();

            foreach ($queues as $q) {
                $rows[] = [
                    $q->id,
                    $q->queue_number,
                    $q->date,
                    $q->patient?->user?->name ?? '-',
                    $q->polyclinic?->name ?? '-',
                    $q->doctor?->user?->name ?? '-',
                    $q->is_priority ? 'Ya' : 'Tidak',
                    $q->status,
                ];
            }
        } elseif ($type === 'payments') {
            $rows[] = ['ID', 'No Transaksi', 'Pasien', 'Metode', 'Biaya Daftar', 'Biaya Obat', 'Total', 'Status', 'Tanggal Bayar'];
            $payments = Payment::with('queue.patient.user')
                ->whereDate('created_at', '>=', $dateFrom)
                ->whereDate('created_at', '<=', $dateTo)
                ->latest()
                ->get();

            foreach ($payments as $p) {
                $rows[] = [
                    $p->id,
                    $p->transaction_number,
                    $p->queue?->patient?->user?->name ?? '-',
                    $p->payment_method,
                    $p->registration_fee,
                    $p->medicine_fee,
                    $p->total_amount,
                    $p->status,
                    $p->paid_at?->toDateTimeString() ?? '-',
                ];
            }
        } else {
            $rows[] = ['ID', 'Nama Obat', 'Stok', 'Satuan', 'Harga'];
            foreach (\App\Models\Medicine::orderBy('name')->get() as $m) {
                $rows[] = [$m->id, $m->name, $m->stock, $m->unit, $m->price];
            }
        }

        $stream = fopen('php://temp', 'r+');
        foreach ($rows as $row) {
            fputcsv($stream, $row);
        }
        rewind($stream);
        $csvContent = stream_get_contents($stream);
        fclose($stream);

        return response($csvContent, 200, [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }
}
