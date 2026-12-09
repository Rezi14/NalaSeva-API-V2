# NalaSeva API V2

**NalaSeva API** adalah backend REST API berbasis **Laravel 13** untuk sistem manajemen layanan dan antrean Puskesmas. API ini menangani alur pelayanan pasien secara menyeluruh—mulai dari pendaftaran antrean online, manajemen jadwal & cuti dokter, pemeriksaan medis & resep obat, verifikasi pembayaran, penyerahan obat di apotek, hingga push notification real-time menggunakan Firebase Cloud Messaging (FCM).

> **Catatan:** Repositori ini murni merupakan backend REST API (tanpa frontend) yang dirancang untuk dikonsumsi oleh aplikasi klien terpisah (web maupun mobile).

---

## Fitur Utama

- **Autentikasi & Manajemen Akun:** Login, registrasi pasien, reset password berbasis OTP, pengelolaan profil, dan registrasi token FCM.
- **Role-Based Access Control (RBAC):** Pembagian hak akses ketat untuk 4 peran (`admin`, `doctor`, `pharmacist`, `patient`) dilengkapi perlindungan anti-IDOR dan *rate limiting*.
- **Antrean Online Cerdas:**
  - Pemesanan antrean diperbolehkan mulai H-7 hingga hari kunjungan.
  - Validasi otomatis terhadap hari libur klinik, cuti dokter, kecocokan jadwal praktik, duplikasi antrean, dan tagihan tertunggak (> 24 jam).
  - Deteksi otomatis status **prioritas** untuk pasien lansia (usia ≥ 60 tahun).
  - Operasional loket: *check-in*, *skip*, dan *recall*.
- **Pemeriksaan Medis & Resep:** Pencatatan hasil pemeriksaan dokter beserta item resep obat (`prescription_items`).
- **Pembayaran:** Unggah bukti pembayaran (disimpan dalam format Base64 Data URI agar persisten pada *ephemeral filesystem* seperti Railway), verifikasi pembayaran oleh admin, serta dukungan pembayaran tunai (*cash pay*).
- **Apotek / Farmasi:** Antrean resep untuk tagihan yang sudah lunas (`paid`), pemanggilan pasien apotek, penyerahan obat (*dispense*) dengan validasi & pengurangan stok otomatis, serta notifikasi FCM ke pasien.
- **Master Data & Soft Deletes:** Pengelolaan data pengguna, poliklinik, dokter, jadwal praktik, hari libur klinik, cuti dokter, obat-obatan, profil Puskesmas, dan pengaturan sistem—lengkap dengan dukungan *soft delete* dan *restore*.

---

## Tech Stack

- **Bahasa & Framework:** PHP `^8.4`, Laravel `^13.0`
- **Autentikasi:** Laravel Sanctum (`^4.0`)
- **Push Notification:** Firebase Cloud Messaging via `kreait/laravel-firebase`
- **Database:** SQLite (default lokal) / PostgreSQL (produksi via Docker)
- **Deployment:** Docker (`php:8.4-fpm-alpine`, Nginx, Supervisor)

---

## Peran Pengguna (Roles)

| Role | Hak Akses Utama |
| :--- | :--- |
| **`admin`** | Manajemen penuh seluruh master data, operasional antrean (*check-in*, *skip*, *recall*), verifikasi pembayaran/tunai, *restore* data terhapus, dashboard statistik, serta manajemen obat & apotek. |
| **`doctor`** | Melihat statistik dashboard, mengubah status praktik pribadi, memperbarui status antrean, dan mengelola hasil pemeriksaan medis serta resep obat. |
| **`pharmacist`** | Mengelola data & stok obat, melihat antrean resep yang sudah lunas, memanggil pasien apotek, dan menyerahkan obat (*dispense*). |
| **`patient`** | Mendaftar & membatalkan antrean sendiri, melihat informasi poli/dokter/jadwal, melihat riwayat pemeriksaan & tagihan sendiri, serta mengunggah bukti pembayaran. |

---

## Ringkasan Endpoint API

Base URL lokal (Laravel Herd): `http://nalaseva-api-v2.test/api`

### Publik (Tanpa Token)
| Method | Endpoint | Keterangan |
| :--- | :--- | :--- |
| `POST` | `/auth/login` | Login pengguna & mendapatkan Sanctum token |
| `POST` | `/auth/register` | Registrasi akun pasien baru |
| `POST` | `/auth/forgot-password/otp` | Permintaan OTP reset password |
| `POST` | `/auth/forgot-password` | Reset password dengan OTP |
| `GET` | `/puskesmas-profile` | Informasi profil Puskesmas |
| `GET` | `/payments/{id}/proof-image` | Melihat gambar bukti pembayaran |

### Autentikasi & Umum (Memerlukan `Bearer Token`)
| Method | Endpoint | Keterangan |
| :--- | :--- | :--- |
| `POST` | `/auth/logout` | Logout & hapus token aktif |
| `GET` | `/auth/profile` | Detail profil pengguna yang sedang login |
| `POST/PUT/PATCH` | `/auth/update-profile` | Perbarui profil pengguna |
| `POST` | `/auth/fcm-token` | Simpan/perbarui token FCM perangkat |
| `GET` | `/dashboard-stats` | Statistik dashboard (`admin`, `doctor`) |

### Sumber Daya & Operasional (Dilindungi Token & Role)
| Modul | Endpoint Utama |
| :--- | :--- |
| **Users** *(Admin)* | `GET/POST/PUT/DELETE /users`, `POST /users/{id}/restore` |
| **Polyclinics** | `GET /polyclinics`, CRUD & `restore` *(Admin)* |
| **Doctors** | `GET /doctors`, CRUD & `restore` *(Admin)*, `PATCH /doctors/me/status` *(Doctor)* |
| **Doctor Schedules** | `GET /doctor-schedules`, CRUD & `restore` *(Admin)* |
| **Clinic Holidays & Doctor Leaves** | `GET /clinic-holidays`, `GET /doctor-leaves`, CRUD *(Admin)* |
| **Patients** | `GET/PUT/PATCH /patients`, `POST/DELETE/restore` *(Admin)* |
| **Queues** | `GET/POST/DELETE /queues`, `PUT/PATCH /queues/{id}` *(Admin, Doctor)*, `checkin` / `skip` / `recall` / `restore` *(Admin)* |
| **Examinations** | `GET /examinations`, `POST/PUT/PATCH/DELETE` *(Admin, Doctor)*, `restore` *(Admin)* |
| **Payments** | `GET /payments`, `POST /payments/{id}/upload-proof`, `verify` & `cash-pay` *(Admin)* |
| **Medicines** | `GET /medicines`, CRUD & `restore` *(Admin, Pharmacist)* |
| **Pharmacy** *(Admin, Pharmacist)* | `GET /pharmacy/queues`, `POST /pharmacy/queues/{id}/call`, `POST /pharmacy/queues/{id}/dispense` |
| **Settings & Profile** *(Admin)* | `GET/PUT /settings`, `PUT /puskesmas-profile` |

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
   git clone https://github.com/Rezi14/NALASEVA-API.git
   cd NALASEVA-API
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
   Sesuaikan `APP_URL` dengan domain Herd Anda:
   ```env
   APP_URL=http://nalaseva-api-v2.test
   ```
   - **Database:** Secara default menggunakan `DB_CONNECTION=sqlite`. Buat file kosong `database/database.sqlite` sebelum migrasi. Jika menggunakan PostgreSQL/MySQL, sesuaikan variabel `DB_*` di `.env`.
   - **Firebase (Opsional untuk lokal):** Letakkan file service account JSON di `storage/app/firebase-auth.json` atau isi `FIREBASE_CREDENTIALS` di `.env` (dapat berupa path file maupun JSON string). Jika tidak dikonfigurasi, API tetap berjalan normal tanpa mengirim push notification.

5. **Jalankan migrasi dan seeder:**
   ```bash
   php artisan migrate --seed
   ```

6. **Akses API:**
   - Dengan **Laravel Herd**: `http://nalaseva-api.test/up` atau `http://nalaseva-api.test/api/puskesmas-profile`
   - Tanpa Herd (menggunakan server bawaan Laravel):
     ```bash
     php artisan serve
     ```
     Lalu akses di `http://127.0.0.1:8000/api/puskesmas-profile`.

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
- Menjalankan Nginx & PHP-FPM melalui Supervisor pada port `${PORT:-80}`

---

## Struktur Proyek

```text
app/
├── Http/
│   ├── Controllers/Api/   # Controller endpoint REST API
│   ├── Middleware/        # RoleMiddleware (RBAC)
│   ├── Requests/          # Form Request validation
│   └── Resources/         # API JSON Resource transformers
├── Models/                # Eloquent Models
├── Services/              # Logika bisnis (Queue, Auth, Doctor, Firebase, dll.)
└── Traits/                # Trait ApiResponse untuk format JSON seragam
database/
├── migrations/            # Skema tabel database
└── seeders/               # Data awal (Admin, Poli, Dokter, Jadwal, Obat, Apoteker)
routes/
└── api.php                # Definisi seluruh route REST API
```

---

## Lisensi

Project ini menggunakan lisensi [MIT](https://opensource.org/licenses/MIT).
