# Rencana Perbaikan & Pengembangan Backend — NalaSeva API

Dokumen ini berisi hasil audit kode pada **NalaSeva API** beserta rekomendasi perbaikan bug, penguatan keamanan, penyempurnaan arsitektur/performa, dan ide pengembangan fitur lanjutan.

> **Catatan:** Dokumen ini disusun sebagai panduan teknis (*actionable backlog*). Tidak ada perubahan kode yang dieksekusi sampai Anda memutuskan prioritas yang ingin dikerjakan.

---

## Ringkasan Prioritas

| Prioritas | Fokus | Dampak |
| :---: | :--- | :--- |
| **P0 (Kritis)** | Bug fungsional & celah keamanan langsung | Fitur rusak di produksi / kebocoran data pasien |
| **P1 (Tinggi)** | Konsistensi API, integritas data, & performa | Frontend mudah terintegrasi & server tidak lemot |
| **P2 (Menengah)** | Refactoring arsitektur & automated testing | Kode lebih mudah dirawat & aman saat update |
| **P3 (Pengembangan)** | Fitur baru bernilai tambah | Pengalaman pengguna & operasional Puskesmas lebih lengkap |

---

## P0 — Perbaikan Kritis (Keamanan & Bug Produksi)

### 1. OTP Reset Password Tidak Benar-Benar Mengirim Email & Disimpan Plaintext
- **Lokasi:** `app/Services/AuthService.php` (baris 61–96)
- **Masalah:**
  1. `requestPasswordResetOtp()` hanya menyimpan OTP ke tabel `password_reset_otps`, tetapi **tidak pernah mengirim email/notifikasi**. Di environment `production`, `AuthController` menyembunyikan `otp_code_testing`, sehingga pengguna di produksi **tidak akan pernah bisa reset password**.
  2. OTP dibuat dengan `rand(100000, 999999)` (tidak aman secara kriptografis) dan disimpan dalam bentuk *plaintext*.
- **Solusi yang Disarankan:**
  - Gunakan `random_int(100000, 999999)` dan simpan hash-nya (`Hash::make($otp)`), lalu verifikasi dengan `Hash::check()`.
  - Buat Laravel Mailable / Notification (misalnya `PasswordResetOtpMail`) dan kirim via `Mail::to($user->email)->queue(...)`.

### 2. Endpoint Bukti Pembayaran Terbuka untuk Publik (Celah Privasi / IDOR)
- **Lokasi:** `routes/api.php` (baris 26) & `app/Http/Controllers/Api/PaymentController.php` (`getProofImage`)
- **Masalah:** `GET /api/payments/{id}/proof-image` berada di luar `auth:sanctum`. Siapa pun bisa menebak ID (`1, 2, 3, ...`) dan mengunduh bukti transfer bank milik semua pasien (yang memuat nama, nomor rekening, dan nominal).
- **Solusi yang Disarankan:**
  - Pindahkan ke dalam `auth:sanctum` dengan pengecekan kepemilikan (`patient` hanya bisa lihat miliknya; `admin`/`pharmacist` bisa lihat semua), **atau** gunakan Laravel **Temporary Signed URL** (`URL::temporarySignedRoute(...)`) yang berlaku sementara (misalnya 10–15 menit).

### 3. Global Exception Handler Menelan `ValidationException` & `AuthenticationException`
- **Lokasi:** `bootstrap/app.php` (baris 20–36)
- **Masalah:** Handler menangkap semua `Throwable` untuk `api/*` lalu memakai `method_exists($e, 'getStatusCode') ? $e->getStatusCode() : 500`. Padahal `ValidationException` dan `AuthenticationException` tidak memiliki `getStatusCode()`, sehingga:
  - Error validasi dari `$request->validate()` (di `MedicineController`, `SettingController`, `PaymentController`) berpotensi mengembalikan **HTTP 500** alih-alih **422** beserta detail field error.
  - Request tanpa token berpotensi mengembalikan **HTTP 500** alih-alih **401 Unauthorized**.
- **Solusi yang Disarankan:**
  - Tangani secara eksplisit `ValidationException` → `422` (dengan `errors`), `AuthenticationException` → `401`, `ModelNotFoundException` / `NotFoundHttpException` → `404`, dan `ThrottleRequestsException` → `429`.

### 4. Role `pharmacist` Masih Bisa Mengubah Profil Pasien Lain
- **Lokasi:** `app/Http/Controllers/Api/PatientController.php` (baris 84–97)
- **Masalah:** Di method `update()`, sistem memblokir `doctor` dan pasien lain, tetapi **lupa memblokir `pharmacist`**. Akibatnya akun apoteker dapat memanggil `PUT /api/patients/{id}` dan mengubah email/NIK pasien mana pun.
- **Tambahan:** Pasien bisa menimpa `national_id` (NIK) melalui `PUT /api/patients/{id}`, padahal `AuthService::updateProfile()` secara sengaja melarang perubahan NIK jika sudah terisi.
- **Solusi yang Disarankan:**
  - Ubah logika menjadi *whitelist*: hanya `admin` atau pemilik akun (`patient` itu sendiri) yang boleh melakukan update.
  - Samakan aturan proteksi NIK: hanya `admin` yang boleh mengubah NIK yang sudah terisi.

### 5. Konflik Role pada `POST /api/examinations`
- **Lokasi:** `routes/api.php` (baris 99–105) & `app/Http/Controllers/Api/ExaminationController.php` (baris 64–68)
- **Masalah:** Route `POST /examinations` mengizinkan `role:admin,doctor`, tetapi `store()` mewajibkan user login memiliki record di tabel `doctors`. Akibatnya, `admin` selalu mendapat error `403`.
- **Solusi yang Disarankan:**
  - Batasi route `POST /examinations` khusus `role:doctor`, **atau** izinkan `admin` menyertakan `doctor_id` (atau otomatis mengambil `doctor_id` dari `$queue->doctor_id`).

---

## P1 — Perbaikan Tinggi (Integritas Data, Performa, & Konsistensi API)

### 6. Duplikasi Registrasi Route API
- **Lokasi:** `bootstrap/app.php` (baris 10) dan `app/Providers/AppServiceProvider.php` (baris 26–28)
- **Masalah:** `routes/api.php` didaftarkan dua kali (sekali di `bootstrap/app.php` via `withRouting(api: ...)`, dan sekali lagi di `AppServiceProvider::boot()`).
- **Solusi yang Disarankan:** Hapus registrasi manual di `AppServiceProvider::boot()`, cukup pertahankan `RateLimiter::for('auth', ...)`.

### 7. Metadata Pagination Hilang pada Endpoint List
- **Lokasi:** `QueueController::index()`, `ExaminationController::index()`, `UserController::index()`
- **Masalah:** Memanggil `$this->successResponse(QueueResource::collection($query->paginate($limit)))` hanya men-serialize array item tanpa `meta` (`current_page`, `last_page`, `per_page`, `total`) dan `links`. Frontend tidak tahu jumlah total halaman.
- **Solusi yang Disarankan:** Tambahkan helper `paginatedResponse()` di `app/Traits/ApiResponse.php` yang menyertakan `data` + `meta` (`current_page`, `last_page`, `per_page`, `total`).

### 8. Pengiriman Push Notification (FCM) Synchronous di Dalam Transaksi Database
- **Lokasi:** `ExaminationController::store()`, `PharmacyController::dispense()`, `PaymentController::verify()`, `PaymentController::cashPay()`, `DoctorController::updateStatus()`
- **Masalah:** Pemanggilan `FirebaseNotificationService::sendToToken()` dilakukan langsung secara *synchronous* (bahkan di dalam `DB::transaction()`). Jika jaringan ke Google FCM lambat/timeout, lock database tertahan dan response API menjadi lambat.
- **Solusi yang Disarankan:**
  - Buat Laravel Queue Job (misalnya `SendFcmNotificationJob implements ShouldQueue`) dan jalankan dengan `->afterCommit()`.
  - Inject `FirebaseNotificationService` lewat Laravel Service Container (Singleton) daripada `new FirebaseNotificationService()` berulang-ulang di setiap request (karena konstruktor membaca file JSON credentials setiap kali di-instantiate).

### 9. Validasi Stok Obat Saat Resep Dibuat & Dukungan Edit Resep
- **Lokasi:** `app/Http/Controllers/Api/ExaminationController.php` (`store` & `update`)
- **Masalah:**
  - Saat dokter membuat resep (`store`), sistem belum mengecek apakah `medicine->stock >= quantity`. Jika stok kurang, masalah baru ketahuan nanti di loket apotek saat pembayaran sudah lunas!
  - `update()` tidak mendukung pembaruan `prescription_items` maupun kalkulasi ulang `payment->medicine_fee` dan `total_amount`.
- **Solusi yang Disarankan:**
  - Validasi ketersediaan stok obat saat dokter membuat resep (atau beri peringatan/soft-reserve stok).
  - Izinkan update resep selama status pembayaran masih `pending`, lalu hitung ulang `medicine_fee` dan `total_amount` secara otomatis.

### 10. Konfigurasi CORS Terpusat (Hapus Hardcode `Access-Control-Allow-Origin: *`)
- **Lokasi:** `bootstrap/app.php` (baris 32–34) & `PaymentController.php` (baris 206–207)
- **Masalah:** Header wildcard `*` di-hardcode secara manual di exception handler dan endpoint gambar.
- **Solusi yang Disarankan:** Publish dan konfigurasi `config/cors.php` dengan daftar domain frontend resmi dari `.env` (`CORS_ALLOWED_ORIGINS`).

---

## P2 — Refactoring Arsitektur, Kualitas Kode, & Testing

### 11. Konsistensi Form Request, Resource, & Penamaan Field
- `StorePatientRequest` dan `UpdatePatientRequest` sudah dibuat di `app/Http/Requests/`, tetapi tidak digunakan di `PatientController`. Sebaiknya disatukan atau dihapus agar tidak membingungkan.
- Seragamkan penamaan field telepon: `AuthController::register` memakai `phone_number`, sedangkan `updateProfile`, `StoreUserRequest`, `StoreDoctorRequest`, dan `PatientController` memakai `phone`.
- Tambahkan `MedicineResource` agar format output `MedicineController` dan `PharmacyController` seragam dengan resource lainnya.
- Pindahkan logika bisnis berat di `ExaminationController::store()` dan `PharmacyController::dispense()` ke Service class (`ExaminationService`, `PharmacyService`) mengikuti pola `QueueService` & `AuthService`.

### 12. Filter & Pencarian pada Endpoint List
Tambahkan query filter yang umum dibutuhkan aplikasi frontend/admin:
- `GET /queues`: filter `date`, `polyclinic_id`, `doctor_id`, `status`, `is_priority`.
- `GET /payments`: filter `status` (`pending`, `waiting_verification`, `paid`, `failed`), `date_from`, `date_to`, dan pagination.
- `GET /pharmacy/queues`: filter `date` dan opsi melihat riwayat resep yang sudah diserahkan (`dispensed=true`).
- `GET /patients` & `GET /doctors`: filter `search` (nama/NIK/email) dan `polyclinic_id`.

### 13. Automated Testing (Feature & Unit Tests)
- Saat ini belum ada test suite menyeluruh untuk alur bisnis utama.
- Prioritaskan Feature Test PHPUnit untuk:
  1. Autentikasi (login, register, OTP reset password, rate limit).
  2. RBAC & Anti-IDOR (pasien tidak bisa akses/ubah data pasien lain, apoteker tidak bisa ubah pasien, dll.).
  3. Aturan booking antrean (H-7, hari libur, cuti dokter, prioritas lansia ≥ 60 tahun, blokir tunggakan > 24 jam).
  4. Alur end-to-end: `Book Queue → Check-In → Examine + Prescription → Pay/Verify → Pharmacy Dispense` (memastikan stok obat berkurang akurat).

---

## P3 — Ide Pengembangan Fitur Baru

1. **Integrasi Payment Gateway Otomatis (Midtrans / Xendit QRIS):**
   - Mengganti alur manual upload bukti transfer + verifikasi admin dengan QRIS dinamis dan *webhook callback* otomatis ke status `paid`.
2. **Riwayat Mutasi Stok Obat (`medicine_stock_logs`):**
   - Mencatat setiap penambahan stok (restock/pembelian) dan pengurangan stok (dispense resep/kedaluwarsa) beserta siapa petugas yang melakukannya, plus notifikasi *low-stock alert* ke apoteker/admin.
3. **Laporan & Ekspor Data (PDF / Excel):**
   - Laporan kunjungan harian/bulanan per poliklinik, laporan pendapatan pembayaran, dan laporan pemakaian obat untuk kebutuhan administrasi Puskesmas.
4. **Pengingat Antrean Otomatis (Laravel Scheduler):**
   - Cron job otomatis untuk mengirim push notification H-1 kunjungan dan auto-cancel antrean `booked` yang tidak melakukan *check-in* melewati jam praktik selesai.
5. **Audit Trail / Activity Log:**
   - Mencatat aksi sensitif (verifikasi pembayaran, perubahan rekam medis, soft-delete/restore data) menggunakan `spatie/laravel-activitylog` atau tabel log khusus.
6. **Manajemen Multi-Sesi & Token Expiration:**
   - Atur masa berlaku token Sanctum (`expiration` di `config/sanctum.php`) dan sediakan endpoint untuk melihat/mencabut sesi perangkat aktif.
