# Dokumentasi API — NalaSeva API V2

Dokumentasi lengkap REST API untuk sistem manajemen layanan & antrean Puskesmas **NalaSeva V2**.

- **Base URL (Lokal / Herd):** `http://nalaseva-api-v2.test/api`
- **Swagger UI Interaktif:** `http://nalaseva-api-v2.test/docs/api` (spec JSON: `/api/openapi.json`)
- **Koleksi Postman V2:** [`docs/NALASEVA-API.postman_collection.json`](./NALASEVA-API.postman_collection.json)

---

## Panduan Umum

### Header Standar
Sertakan header berikut pada setiap request:

```http
Accept: application/json
Content-Type: application/json
Authorization: Bearer <access_token>   # Khusus endpoint terproteksi
```

### Format Response Standar

**Sukses (`200` / `201`):**
```json
{
  "status": "success",
  "message": "Pesan keberhasilan",
  "data": {}
}
```

**Sukses dengan Pagination (`200`):**
```json
{
  "status": "success",
  "message": "Pesan keberhasilan",
  "data": [],
  "meta": {
    "current_page": 1,
    "last_page": 5,
    "per_page": 20,
    "total": 95
  }
}
```

**Error (`400` / `401` / `403` / `404` / `422` / `429` / `500`):**
```json
{
  "status": "error",
  "message": "Pesan kesalahan",
  "errors": { "field": ["Detail error validasi (khusus 422)"] }
}
```

### Rate Limiting
- Endpoint autentikasi (`/auth/login`, `/auth/register`, `/auth/forgot-password*`): menggunakan limiter `throttle:auth`.
- Booking antrean (`POST /queues`) & unggah bukti pembayaran (`POST /payments/{id}/upload-proof`): maksimal **5 request per menit** (`throttle:5,1`).

### Cara Pakai Koleksi Postman
1. Buka Postman → klik **Import** → pilih file `docs/NALASEVA-API.postman_collection.json`.
2. Pastikan variabel koleksi `base_url` mengarah ke server Anda (default: `http://nalaseva-api.test/api`).
3. Jalankan salah satu request Login di folder **01. Auth & Profile** (misalnya `Login (Admin)`).
4. Token Bearer (`data.access_token`) akan otomatis disimpan ke variabel `{{token}}` dan langsung dipakai di semua endpoint terproteksi.

---

## 1. Auth & Profile

### `POST /auth/login` *(Publik)*
Login pengguna dan mendapatkan Sanctum Bearer token.

**Request Body:**
```json
{
  "email": "admin@admin.com",
  "password": "password123"
}
```

**Response `200`:**
```json
{
  "status": "success",
  "message": "Login berhasil",
  "data": {
    "user": { "id": 1, "name": "Admin Utama NalaSeva", "email": "admin@admin.com", "role": "admin" },
    "access_token": "1|xxxxxxxxxxxxxxxxxxxx",
    "token_type": "Bearer"
  }
}
```

### `POST /auth/register` *(Publik)*
Registrasi akun pasien baru.

| Field | Tipe | Validasi |
| :--- | :--- | :--- |
| `name` | string | wajib, maks 255 |
| `email` | string | wajib, format email, unik |
| `password` | string | wajib, min 8 karakter |
| `national_id` | string | wajib, tepat 16 digit (NIK), unik |
| `phone_number` | string | wajib, maks 20 |
| `gender` | string | wajib, `Laki-laki` atau `Perempuan` |
| `birth_date` | string | wajib, format `YYYY-MM-DD` |
| `address` | string | wajib |

### `POST /auth/forgot-password/otp` *(Publik)*
Meminta kode OTP 6 digit untuk reset password. Di environment non-produksi, kode OTP juga dikembalikan pada `data.otp_code_testing`.

**Request Body:** `{ "email": "...", "national_id": "16_digit_nik" }`

### `POST /auth/forgot-password` *(Publik)*
Memverifikasi OTP dan mengganti password.

**Request Body:**
```json
{
  "email": "budi.pasien@example.com",
  "national_id": "1571010101950001",
  "otp_code": "123456",
  "new_password": "newpassword123"
}
```

### Endpoint Akun Terproteksi *(Semua Role)*
| Method | Endpoint | Body / Keterangan |
| :--- | :--- | :--- |
| `GET` | `/auth/profile` | Mengambil profil pengguna login beserta relasi `patient`/`doctor` |
| `POST/PUT/PATCH` | `/auth/update-profile` | Opsional: `name`, `email`, `phone`, `address`, `national_id` (16 digit), `gender`, `birth_date` (`YYYY-MM-DD`) |
| `POST` | `/auth/fcm-token` | `{ "fcm_token": "device_fcm_token" }` |
| `POST` | `/auth/logout` | Menghapus token Sanctum aktif |

---

## 2. Dashboard, Profil Puskesmas & Pengaturan

| Method | Endpoint | Role | Body / Keterangan |
| :--- | :--- | :--- | :--- |
| `GET` | `/dashboard-stats` | `admin`, `doctor` | Statistik ringkasan operasional Puskesmas |
| `GET` | `/puskesmas-profile` | Publik | Detail profil Puskesmas |
| `PUT` | `/puskesmas-profile` | `admin` | Wajib: `name`, `address`, `phone`, `email`; Opsional: `logo_url`, `latitude` (-90..90), `longitude` (-180..180) |
| `GET` | `/settings` | `admin` | Mengambil `registration_fee` & `slot_duration_minutes` |
| `PUT` | `/settings` | `admin` | Opsional: `registration_fee` (numeric ≥ 0), `slot_duration_minutes` (integer 1–120) |

---

## 3. Users *(Khusus Admin)*

| Method | Endpoint | Keterangan |
| :--- | :--- | :--- |
| `GET` | `/users` | Daftar user (query opsional: `page`, `per_page`, `paginate`) |
| `GET` | `/users/{id}` | Detail user |
| `POST` | `/users` | Tambah user baru (`role`: `doctor` atau `patient`) |
| `PUT/PATCH` | `/users/{id}` | Perbarui data user |
| `DELETE` | `/users/{id}` | Soft delete user (ikut menonaktifkan relasi patient/doctor) |
| `POST` | `/users/{id}/restore` | Pulihkan user yang terhapus |

**Body `POST /users`:** `name`, `email`, `password` (min 6), `role` (`doctor`\|`patient`), `phone`, `address`, `national_id` (16 digit), `gender` (`Laki-laki`\|`Perempuan`), `birth_date` (`YYYY-MM-DD`).

---

## 4. Polyclinics (Poliklinik)

| Method | Endpoint | Role | Keterangan |
| :--- | :--- | :--- | :--- |
| `GET` | `/polyclinics` | Semua | Daftar poliklinik |
| `GET` | `/polyclinics/{id}` | Semua | Detail poliklinik |
| `POST` | `/polyclinics` | `admin` | Body: `code` (maks 5 karakter `A-Z0-9`, unik), `name`, `description` (opsional) |
| `PUT/PATCH` | `/polyclinics/{id}` | `admin` | Perbarui poliklinik |
| `DELETE` | `/polyclinics/{id}` | `admin` | Soft delete poliklinik |
| `POST` | `/polyclinics/{id}/restore` | `admin` | Pulihkan poliklinik |

---

## 5. Doctors & Doctor Schedules

### Doctors
| Method | Endpoint | Role | Keterangan |
| :--- | :--- | :--- | :--- |
| `GET` | `/doctors` | Semua | Daftar dokter |
| `GET` | `/doctors/{id}` | Semua | Detail dokter |
| `POST` | `/doctors` | `admin` | Body: `name`, `email`, `password` (min 6), `polyclinic_id`, `specialization`, `license_number`, `national_id` (16 digit), `gender`, `birth_date`, `phone`, `address` |
| `PUT/PATCH` | `/doctors/{id}` | `admin` | Perbarui profil & data dokter |
| `DELETE` | `/doctors/{id}` | `admin` | Soft delete dokter |
| `POST` | `/doctors/{id}/restore` | `admin` | Pulihkan dokter |
| `PATCH` | `/doctors/me/status` | `doctor` | Body: `{ "is_online": true \| false }`. Jika `false`, mengirim notifikasi FCM ke admin. |

### Doctor Schedules
| Method | Endpoint | Role | Keterangan |
| :--- | :--- | :--- | :--- |
| `GET` | `/doctor-schedules` | Semua | Daftar jadwal praktik (query opsional: `polyclinic_id`, `date` format `YYYY-MM-DD`) |
| `GET` | `/doctor-schedules/{id}` | Semua | Detail jadwal |
| `POST` | `/doctor-schedules` | `admin` | Body: `doctor_id`, `day_of_week`, `start_time` (`HH:mm`), `end_time` (`HH:mm`, setelah `start_time`) |
| `PUT/PATCH` | `/doctor-schedules/{id}` | `admin` | Perbarui jadwal |
| `DELETE` | `/doctor-schedules/{id}` | `admin` | Soft delete jadwal |
| `POST` | `/doctor-schedules/{id}/restore` | `admin` | Pulihkan jadwal |

---

## 6. Clinic Holidays & Doctor Leaves

### Clinic Holidays (Hari Libur Klinik)
| Method | Endpoint | Role | Body / Keterangan |
| :--- | :--- | :--- | :--- |
| `GET` | `/clinic-holidays` | Semua | Daftar hari libur klinik |
| `GET` | `/clinic-holidays/{id}` | Semua | Detail hari libur |
| `POST` | `/clinic-holidays` | `admin` | `holiday_date` (`YYYY-MM-DD`, unik), `description` (opsional) |
| `PUT/PATCH` | `/clinic-holidays/{id}` | `admin` | Perbarui hari libur |
| `DELETE` | `/clinic-holidays/{id}` | `admin` | Hapus hari libur |

### Doctor Leaves (Cuti Dokter)
| Method | Endpoint | Role | Body / Keterangan |
| :--- | :--- | :--- | :--- |
| `GET` | `/doctor-leaves` | Semua | Daftar cuti dokter (query opsional: `doctor_id`) |
| `GET` | `/doctor-leaves/{id}` | Semua | Detail cuti dokter |
| `POST` | `/doctor-leaves` | `admin` | `doctor_id`, `leave_date` (`YYYY-MM-DD`), `reason` (opsional) |
| `PUT/PATCH` | `/doctor-leaves/{id}` | `admin` | Perbarui cuti dokter |
| `DELETE` | `/doctor-leaves/{id}` | `admin` | Hapus cuti dokter |

---

## 7. Patients (Pasien)

| Method | Endpoint | Role | Keterangan |
| :--- | :--- | :--- | :--- |
| `GET` | `/patients` | Semua | Daftar pasien (terfilter kepemilikan untuk role `patient`) |
| `GET` | `/patients/{id}` | Semua | Detail pasien |
| `POST` | `/patients` | `admin` | Body: `name`, `email`, `password` (min 6), `national_id` (16 digit), `gender`, `birth_date`, `phone`, `address` |
| `PUT/PATCH` | `/patients/{id}` | Semua* | Perbarui data pasien (*pasien hanya bisa memperbarui datanya sendiri*) |
| `DELETE` | `/patients/{id}` | `admin` | Soft delete pasien |
| `POST` | `/patients/{id}/restore` | `admin` | Pulihkan pasien |

---

## 8. Queues (Antrean)

| Method | Endpoint | Role | Keterangan |
| :--- | :--- | :--- | :--- |
| `GET` | `/queues` | Semua | Daftar antrean (otomatis difilter berdasarkan role; mendukung `page`, `per_page`, `paginate`) |
| `GET` | `/queues/{id}` | Semua | Detail antrean (dengan proteksi anti-IDOR) |
| `POST` | `/queues` | Semua | Booking antrean online (`throttle:5,1`) |
| `PUT/PATCH` | `/queues/{id}` | `admin`, `doctor` | Ubah status antrean: `booked`, `waiting`, `examining`, `completed`, `cancelled` |
| `DELETE` | `/queues/{id}` | Semua | Pembatalan / hapus antrean |
| `POST` | `/queues/{id}/checkin` | `admin` | Check-in pasien di loket (body opsional: `{ "reason": "..." }`) |
| `POST` | `/queues/{id}/skip` | `admin` | Lewati antrean pasien |
| `POST` | `/queues/{id}/recall` | `admin` | Panggil ulang antrean yang terlewati |
| `POST` | `/queues/{id}/restore` | `admin` | Pulihkan antrean terhapus |

**Body `POST /queues`:**
```json
{
  "patient_id": 1,
  "polyclinic_id": 1,
  "doctor_id": 1,
  "doctor_schedule_id": 1,
  "date": "2026-12-10"
}
```
> **Aturan Bisnis Booking:**
> - Hanya dapat mendaftar H-7 sampai hari ini.
> - Ditolak jika tanggal jatuh pada hari libur klinik, dokter cuti, jadwal tidak cocok, sudah ada antrean aktif di poli & tanggal yang sama, atau memiliki tagihan `pending` > 24 jam.
> - Pasien berusia ≥ 60 tahun otomatis mendapat `is_priority = true`.

---

## 9. Examinations (Pemeriksaan & Resep)

| Method | Endpoint | Role | Keterangan |
| :--- | :--- | :--- | :--- |
| `GET` | `/examinations` | Semua | Daftar pemeriksaan (query opsional: `patient_user_id`, `page`, `per_page`, `paginate`) |
| `GET` | `/examinations/{id}` | Semua | Detail pemeriksaan beserta item resep |
| `POST` | `/examinations` | `admin`, `doctor` | Buat catatan pemeriksaan & resep obat (otomatis membuat tagihan pembayaran) |
| `PUT/PATCH` | `/examinations/{id}` | `admin`, `doctor` | Perbarui hasil pemeriksaan |
| `DELETE` | `/examinations/{id}` | `admin`, `doctor` | Soft delete pemeriksaan |
| `POST` | `/examinations/{id}/restore` | `admin` | Pulihkan pemeriksaan |

**Body `POST /examinations`:**
```json
{
  "queue_id": 1,
  "complaint": "Demam dan sakit kepala sejak 2 hari lalu",
  "diagnosis": "ISPA ringan",
  "treatment": "Istirahat cukup dan minum obat teratur",
  "prescription_items": [
    {
      "medicine_id": 1,
      "quantity": 2,
      "instruction": "3x1 sesudah makan"
    }
  ]
}
```

---

## 10. Payments (Pembayaran)

| Method | Endpoint | Role | Keterangan |
| :--- | :--- | :--- | :--- |
| `GET` | `/payments` | Semua | Daftar tagihan pembayaran (filter: `status`, `date_from`, `date_to`, `page`, `per_page`; `patient` hanya melihat tagihannya sendiri) |
| `GET` | `/payments/{id}` | Semua | Detail pembayaran beserta rincian obat |
| `POST` | `/payments/{id}/upload-proof` | Semua | `multipart/form-data` dengan field `payment_proof` (`jpeg`/`png`/`jpg`, maks 2MB). Status berubah menjadi `waiting_verification` (`throttle:5,1`). |
| `GET` | `/payments/{id}/proof-image` | `admin`, `pharmacist`, pemilik | Mengembalikan gambar bukti pembayaran langsung (`Content-Type: image/*`), memerlukan Bearer Token |
| `POST` | `/payments/{id}/qris` | `admin`, pemilik | Membuat kode QRIS (`qris_payload`, `gateway_reference`, `qris_expires_at`) dan mengatur `payment_method = qris` |
| `POST` | `/payments/webhook` | Payment Gateway (HMAC) | Webhook otomatis pelunasan QRIS. Wajib menyertakan header `X-Callback-Signature` (HMAC-SHA256 dari raw JSON body menggunakan `PAYMENT_GATEWAY_WEBHOOK_SECRET`). Body: `{ "transaction_number": "...", "status": "paid" \| "failed" }` |
| `POST` | `/payments/{id}/verify` | `admin` | Body: `{ "status": "paid" \| "failed" }`. Jika `paid`, mengirim notifikasi FCM ke pasien. |
| `POST` | `/payments/{id}/cash-pay` | `admin` | Mencatat pembayaran tunai langsung sebagai `paid` dan mengirim notifikasi FCM ke pasien. |

---

## 11. Medicines & Pharmacy (Obat & Apotek)

### Medicines (Data Obat)
| Method | Endpoint | Role | Keterangan |
| :--- | :--- | :--- | :--- |
| `GET` | `/medicines` | Semua | Daftar obat (query opsional: `search`, `page`, `per_page`) |
| `GET` | `/medicines/{id}` | Semua | Detail obat |
| `POST` | `/medicines` | `admin`, `pharmacist` | Body: `name` (unik), `stock` (integer ≥ 0), `unit`, `price` (numeric ≥ 0) |
| `PUT/PATCH` | `/medicines/{id}` | `admin`, `pharmacist` | Perbarui data/stok obat |
| `DELETE` | `/medicines/{id}` | `admin`, `pharmacist` | Soft delete obat |
| `GET` | `/medicines/low-stock` | `admin`, `pharmacist` | Daftar obat dengan stok ≤ `low_stock_threshold` (query opsional: `threshold`) |
| `POST` | `/medicines/{id}/restock` | `admin`, `pharmacist` | Tambah stok obat (`quantity` integer ≥ 1, `notes` opsional) & catat ke `medicine_stock_logs` |
| `GET` | `/medicines/{id}/stock-logs` | `admin`, `pharmacist` | Riwayat mutasi stok obat (`in`, `out`, `adjustment`) ber-pagination |
| `POST` | `/medicines/{id}/restore` | `admin`, `pharmacist` | Pulihkan obat |

### Pharmacy (Loket Apotek)
| Method | Endpoint | Role | Keterangan |
| :--- | :--- | :--- | :--- |
| `GET` | `/pharmacy/queues` | `admin`, `pharmacist` | Daftar resep dari pembayaran `paid` (filter opsional: `date`, `dispensed=true\|false`, `page`, `per_page`) |
| `POST` | `/pharmacy/queues/{id}/call` | `admin`, `pharmacist` | Memanggil pasien ke loket apotek via notifikasi FCM (`{id}` = `payment_id`) |
| `POST` | `/pharmacy/queues/{id}/dispense` | `admin`, `pharmacist` | Menyerahkan obat, mengurangi stok otomatis, mencatat stock log `out`, mengirim *low-stock alert* ke staf jika stok menipis, dan mengirim notifikasi FCM ke pasien |

---

## 12. Laporan, Audit Trail & OpenAPI *(V2 / P3)*

| Method | Endpoint | Role | Keterangan |
| :--- | :--- | :--- | :--- |
| `GET` | `/reports/summary` | `admin` | Rekap operasional berdasarkan `date_from` & `date_to` (kunjungan per status/poli/dokter, pendapatan per metode bayar, dan top 10 obat) |
| `GET` | `/reports/export` | `admin` | Unduh laporan CSV. Query wajib: `type=queues\|payments\|medicines`; opsional: `date_from`, `date_to` |
| `GET` | `/activity-logs` | `admin` | Audit trail aksi sensitif sistem. Filter opsional: `action`, `user_id`, `date_from`, `date_to`, `page`, `per_page` |
| `GET` | `/openapi.json` | Publik | Spesifikasi OpenAPI 3.0.3 JSON (tampilan Swagger UI interaktif tersedia di `GET /docs/api`) |
