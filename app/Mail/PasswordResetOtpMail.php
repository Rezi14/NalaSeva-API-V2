<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class PasswordResetOtpMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $userName,
        public string $otpCode,
        public int $expiresInMinutes = 15,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Kode OTP Reset Password - NalaSeva',
        );
    }

    public function content(): Content
    {
        $html = "<p>Halo <strong>" . e($this->userName) . "</strong>,</p>"
            . "<p>Berikut adalah kode OTP untuk mengatur ulang password akun NalaSeva Anda:</p>"
            . "<h2 style=\"letter-spacing: 4px;\">" . e($this->otpCode) . "</h2>"
            . "<p>Kode ini berlaku selama <strong>{$this->expiresInMinutes} menit</strong>. Jangan bagikan kode ini kepada siapa pun.</p>"
            . "<p>Jika Anda tidak meminta reset password, abaikan email ini.</p>";

        return new Content(
            htmlString: $html,
        );
    }
}
