# NalaSeva API V2

**NalaSeva API V2** adalah backend REST API berbasis **Laravel 13** untuk sistem manajemen layanan dan antrean Puskesmas. Versi V2 ini mencakup penguatan keamanan, perbaikan performa, konsistensi API, automated testing, serta fitur operasional lanjutan seperti QRIS Payment Gateway + Webhook, log mutasi stok obat + *low-stock alert*, laporan & ekspor CSV, audit trail, dan dokumentasi interaktif OpenAPI/Swagger.

> **Catatan:** Repositori ini murni merupakan backend REST API (tanpa frontend) yang dirancang untuk dikonsumsi oleh aplikasi klien terpisah (web maupun mobile).

---

## Fitur Utama

- **Autentikasi & Keamanan (RBAC + Anti-IDOR):**
  - Login, registrasi pasien, reset password berbasis **OTP ter-hash + kirim email otomatis** (`PasswordResetOtpMail`), pengelolaan profil, dan registrasi token FCM.
  - Kontrol akses ketat untuk 4 peran (`admin`, `doctor`, `pharmacist`, `patient`), *rate limiting*, proteksi NIK, serta proteksi autentikasi & kepemilikan pada bukti pembayaran.
  - Penanganan exception JSON terstandarisasi (`401`, `403`, `404`, `422` beserta detail `errors`, `429`, `500`) dan konfigurasi CORS terpusat (`config/cors.php`).
- **Antrean Online Cerdas:**
  - Booking H-7 hingga hari kunjungan dengan validasi hari libur klinik, cuti dokter, kecocokan jadwal, duplikasi antrean, dan tagihan tertunggak.
  - Deteksi otomatis status **prioritas** untuk pasien lansia (usia ≥ 60 tahun).
  - Operasional loket (*check-in*, *skip*, *recall*) serta scheduler otomatis *cancel no-show* & rekalkulasi estimasi waktu tunggu.
- **Pemeriksaan Medis & Resep:**
  - Pencatatan diagnosis dan resep obat dengan **validasi kecukupan stok obat secara langsung**.
  - Dukungan perubahan resep beserta kalkulasi ulang tagihan selama pembayaran masih berstatus `pending`.
- **Pembayaran (Transfer Bank, Tunai, & QRIS + Webhook):**
  - Upload bukti transfer (Base64 Data URI), verifikasi admin, dan pembayaran tunai (*cash pay*).
  - **QRIS Payment Gateway** (`POST /api/payments/{id}/qris`) dengan mode *simulator* lokal & dukungan Midtrans, serta **Webhook otomatis terverifikasi HMAC-SHA256** (`POST /api/payments/webhook`).
  - Scheduler otomatis *auto-expire* tagihan tertunggak sesuai `payment_expiry_hours`.
- **Apotek, Mutasi Stok Obat, & Low-Stock Alert:**
  - Antrean resep untuk tagihan lunas (`paid`), pemanggilan pasien, dan penyerahan obat (`dispense`) dengan pengurangan stok otomatis.
  - **Log Mutasi Stok Obat** (`medicine_stock_logs`) untuk setiap stok masuk (`in`), penyesuaian (`adjustment`), dan keluar (`out`).
  - **Low-Stock Alert** otomatis via FCM ke admin & apoteker bila stok obat ≤ `low_stock_threshold`, plus endpoint `restock`, `low-stock`, dan `stock-logs`.
- **Notifikasi Async (FCM Queue Job):**
  - Seluruh push notification Firebase Cloud Messaging dijalankan secara *asynchronous* melalui `SendFcmNotificationJob` (`afterCommit`).
- **Laporan Operasional, Audit Trail, & Dokumentasi Interaktif:**
  - Rekap kunjungan, pendapatan per metode bayar, dan top 10 obat (`GET /api/reports/summary`) serta **ekspor CSV** (`GET /api/reports/export`).
  - **Audit Trail (`activity_logs`)** yang mencatat aksi sensitif sistem (`GET /api/activity-logs`).
  - Dukungan query `?only_trashed=1` (terproteksi role) di seluruh 8 modul *soft-delete* untuk menampilkan Tab Tempat Sampah & fitur *Restore* di frontend.
  - **Swagger UI Interaktif** di `/docs/api` dan spesifikasi **OpenAPI 3.0.3** di `/api/openapi.json`.

---

## Frontend Pendamping (100% Terintegrasi)

Backend ini telah diintegrasikan secara penuh dengan 3 pilihan frontend:
- **[NALASEVA-WEB](https://github.com/Rezi14/NALASEVA-WEB)** — Laravel 13 Blade + Tailwind CSS + Alpine.js
- **[NALASEVA-VUE](https://github.com/Rezi14/NALASEVA-VUE)** — Vue 3 + TypeScript + Pinia SPA
- **[NALASEVA-REACT](https://github.com/Rezi14/NALASEVA-REACT)** — React 19 + TypeScript + Context API SPA

---

## Tech Stack

- **Bahasa & Framework:** PHP `^8.4`, Laravel `^13.0`
- **Autentikasi:** Laravel Sanctum (`^4.0`)
- **Push Notification:** Firebase Cloud Messaging via `kreait/laravel-firebase` + Laravel Queue
- **Database:** SQLite (default lokal) / PostgreSQL (produksi via Docker)
- **Deployment:** Docker (`php:8.4-fpm-alpine`, Nginx, Supervisor dengan `queue:work` & `schedule:run`)

---

## Dokumentasi API, ERD, & Postman

- **Skema Database / ERD (Mermaid + Kamus Data):** [`ERD.md`](./ERD.md)
- **Swagger UI Interaktif:** `http://nalaseva-api-v2.test/docs/api`
- **OpenAPI 3.0 Spec (JSON):** `http://nalaseva-api-v2.test/api/openapi.json`
- **Dokumentasi Markdown Lengkap:** [`docs/API_DOCS.md`](./docs/API_DOCS.md)
- **Koleksi Postman V2 (12 folder, 95 request, auto-save token & auto-sign HMAC webhook):** [`docs/NALASEVA-API.postman_collection.json`](./docs/NALASEVA-API.postman_collection.json)

---

## Instalasi & Menjalankan Secara Lokal

### Prasyarat
- **PHP 8.4** (sesuai `.php-version`)
- **Composer**
- **Laravel Herd** (direkomendasikan) atau web server lokal lainnya
- **SQLite** (default) atau **PostgreSQL / MySQL**

### Langkah-langkah (Menggunakan Laravel Herd)

1. **Clone repositori** ke dalam folder Herd Paths Anda (misalnya `D:\Herd`):
   ```bash
   git clone https://github.com/Rezi14/NALASEVA-API-V2.git
   cd NALASEVA-API-V2
   ```

2. **Install dependency PHP:**
   ```bash
   composer install
   ```

3. **Salin file environment & generate application key:**
   ```bash
   cp .env.example .env
   php artisan key:generate
   ```
   *(Di Windows PowerShell, gunakan `copy .env.example .env`)*

4. **Konfigurasi `.env`:**
   ```env
   APP_NAME="NalaSeva API V2"
   APP_URL=http://nalaseva-api-v2.test

   # Opsional: CORS & Payment Gateway QRIS
   CORS_ALLOWED_ORIGINS=*
   PAYMENT_GATEWAY_DRIVER=simulator
   PAYMENT_GATEWAY_WEBHOOK_SECRET=nalaseva-dev-webhook-secret
   ```
   - **Database:** Secara default menggunakan `DB_CONNECTION=sqlite`. Buat file kosong `database/database.sqlite` sebelum migrasi. Jika menggunakan PostgreSQL/MySQL, sesuaikan variabel `DB_*` di `.env`.
   - **Firebase (Opsional untuk lokal):** Letakkan service account JSON di `storage/app/firebase-auth.json` atau isi `FIREBASE_CREDENTIALS` di `.env`.

5. **Jalankan migrasi dan seeder:**
   ```bash
   php artisan migrate --seed
   ```

6. **Akses API & Dokumentasi:**
   - **Health Check:** `http://nalaseva-api-v2.test/up`
   - **Swagger UI:** `http://nalaseva-api-v2.test/docs/api`
   - **Base API URL:** `http://nalaseva-api-v2.test/api`
   - *(Opsional untuk memproses antrean FCM di lokal)*: jalankan `php artisan queue:work` di terminal terpisah.

---

## Menjalankan Automated Test

Project ini dilengkapi PHPUnit Feature Tests untuk keamanan, RBAC/anti-IDOR, OTP, pagination, alur klinis end-to-end, scheduler, stok obat, QRIS webhook, laporan, audit trail, dan OpenAPI:

```bash
php artisan test
```

---

## Akun Default (Hasil Seeder)

Setelah menjalankan `php artisan migrate --seed`, akun berikut otomatis tersedia dengan password default **`password123`**:

| Role | Email Contoh | Password |
| :--- | :--- | :--- |
| **Admin** | `admin@admin.com` (`admin2@admin.com` – `admin5@admin.com`) | `password123` |
| **Doctor** | `dr.andi@dokter.com`, `dr.siti@dokter.com`, `drg.budi@dokter.com`, `dr.rina@dokter.com`, `dr.hendra@dokter.com` | `password123` |
| **Pharmacist** | `apoteker@apoteker.com` (`apoteker2@apoteker.com` – `apoteker5@apoteker.com`) | `password123` |

---

## Deployment (Docker / Railway)

Project ini menyertakan `Dockerfile` dan `supervisord.conf` berbasis `php:8.4.14-fpm-alpine` dengan Nginx dan driver PostgreSQL (`pdo_pgsql`). Saat container dijalankan, aplikasi otomatis melakukan:
- Optimasi cache (`config:cache`, `route:cache`, `view:cache`)
- Pembuatan symlink storage (`storage:link --force`)
- Migrasi database otomatis (`migrate --force`)
- Menjalankan Nginx, PHP-FPM, Laravel Scheduler (`schedule:run`), dan Queue Worker (`queue:work --sleep=3 --tries=3 --max-time=3600`) melalui Supervisor pada port `${PORT:-80}`

---

## Lisensi

Project ini menggunakan lisensi [MIT](https://opensource.org/licenses/MIT).
