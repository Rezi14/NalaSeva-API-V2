<?php

namespace App\Services;

use App\Models\Payment;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Exception;

class PaymentGatewayService
{
    public function createQris(Payment $payment): array
    {
        $driver = env('PAYMENT_GATEWAY_DRIVER', 'simulator');
        $expiresAt = now()->addMinutes(30);

        if ($driver === 'midtrans') {
            $serverKey = env('PAYMENT_GATEWAY_SERVER_KEY');
            $baseUrl = env('PAYMENT_GATEWAY_IS_PRODUCTION', false)
                ? 'https://api.midtrans.com/v2/charge'
                : 'https://api.sandbox.midtrans.com/v2/charge';

            if (!$serverKey) {
                throw new Exception('PAYMENT_GATEWAY_SERVER_KEY belum dikonfigurasi.', 500);
            }

            $response = Http::withBasicAuth($serverKey, '')
                ->acceptJson()
                ->post($baseUrl, [
                    'payment_type'        => 'qris',
                    'transaction_details' => [
                        'order_id'     => $payment->transaction_number,
                        'gross_amount' => (int) round((float) $payment->total_amount),
                    ],
                ]);

            if (!$response->successful()) {
                throw new Exception('Gagal membuat QRIS di Midtrans: ' . $response->body(), 502);
            }

            $body = $response->json();
            return [
                'gateway_reference' => $body['transaction_id'] ?? ('MID-' . Str::upper(Str::random(10))),
                'qris_payload'      => $body['qr_string'] ?? ($body['actions'][0]['url'] ?? ''),
                'qris_expires_at'   => $expiresAt,
            ];
        }

        // Default: Simulator lokal/testing (EMVCo-style QRIS payload)
        $reference = 'QRIS-SIM-' . date('YmdHis') . '-' . Str::upper(Str::random(6));
        $amountInt = (int) round((float) $payment->total_amount);
        $qrisPayload = "00020101021226580016ID.CO.NALASEVA.WWW0215{$payment->transaction_number}520480995303360540{$amountInt}5802ID5914PUSKESMAS NALA6010KOTA JAMBI6304" . strtoupper(substr(md5($reference), 0, 4));

        return [
            'gateway_reference' => $reference,
            'qris_payload'      => $qrisPayload,
            'qris_expires_at'   => $expiresAt,
        ];
    }

    public function verifyWebhookSignature(string $rawBody, ?string $signature): bool
    {
        if (empty($signature)) {
            return false;
        }

        $secret = env('PAYMENT_GATEWAY_WEBHOOK_SECRET', 'nalaseva-dev-webhook-secret');
        $expected = hash_hmac('sha256', $rawBody, $secret);

        return hash_equals($expected, $signature);
    }
}
