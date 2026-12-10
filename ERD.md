# Entity Relationship Diagram (ERD) — NalaSeva API V2

Dokumen ini menjelaskan skema basis data lengkap untuk **NalaSeva API V2** berdasarkan seluruh file migrasi di `database/migrations/` (17 tabel domain bisnis, di luar tabel internal Laravel `personal_access_tokens`, `sessions`, dan `cache`).

---

## 1. Diagram ERD (Mermaid)

```mermaid
erDiagram
    users ||--o| patients : "has profile (1:1)"
    users ||--o| doctors : "has profile (1:1)"
    users ||--o{ medicine_stock_logs : "performed by (1:N)"
    users ||--o{ activity_logs : "acted by (1:N)"

    polyclinics ||--o{ doctors : "employs (1:N)"
    polyclinics ||--o{ queues : "receives (1:N)"

    doctors ||--o{ doctor_schedules : "has schedule (1:N)"
    doctors ||--o{ doctor_leaves : "takes leave (1:N)"
    doctors ||--o{ queues : "handles (1:N)"
    doctors ||--o{ examinations : "performs (1:N)"

    patients ||--o{ queues : "books (1:N)"

    doctor_schedules ||--o{ queues : "scheduled in (1:N)"

    queues ||--o| examinations : "results in (1:1)"
    queues ||--o| payments : "billed via (1:1)"

    examinations ||--o{ prescription_items : "contains (1:N)"
    examinations ||--o| payments : "referenced by (1:1)"

    medicines ||--o{ prescription_items : "prescribed in (1:N)"
    medicines ||--o{ medicine_stock_logs : "tracks stock (1:N)"

    payments ||--o{ medicine_stock_logs : "dispenses stock (1:N)"

    users {
        bigint id PK
        string name
        string email UK
        string password
        enum role "admin|doctor|patient|pharmacist"
        string phone
        text address
        string national_id UK
        enum gender "Laki-laki|Perempuan"
        date birth_date
        string fcm_token "nullable"
        timestamp created_at
        timestamp updated_at
        timestamp deleted_at "soft delete"
    }

    patients {
        bigint id PK
        bigint user_id FK
        string medical_record_number UK
        timestamp created_at
        timestamp updated_at
        timestamp deleted_at "soft delete"
    }

    polyclinics {
        bigint id PK
        string code UK
        string name
        text description "nullable"
        timestamp created_at
        timestamp updated_at
        timestamp deleted_at "soft delete"
    }

    doctors {
        bigint id PK
        bigint user_id FK
        bigint polyclinic_id FK
        string specialization
        string license_number UK
        boolean is_online
        timestamp created_at
        timestamp updated_at
        timestamp deleted_at "soft delete"
    }

    doctor_schedules {
        bigint id PK
        bigint doctor_id FK
        enum day_of_week "monday..sunday"
        time start_time
        time end_time
        timestamp created_at
        timestamp updated_at
        timestamp deleted_at "soft delete"
    }

    doctor_leaves {
        bigint id PK
        bigint doctor_id FK
        date leave_date
        string reason "nullable"
        timestamp created_at
        timestamp updated_at
        timestamp deleted_at "soft delete"
    }

    clinic_holidays {
        bigint id PK
        date holiday_date
        string description "nullable"
        timestamp created_at
        timestamp updated_at
        timestamp deleted_at "soft delete"
    }

    queues {
        bigint id PK
        bigint patient_id FK
        bigint polyclinic_id FK
        bigint doctor_id FK
        bigint doctor_schedule_id FK "nullable"
        string queue_number
        date date
        enum status "booked|waiting|examining|completed|cancelled"
        timestamp check_in_time "nullable"
        timestamp called_time "nullable"
        boolean is_priority
        string reason "nullable"
        int recall_count
        time estimated_service_time "nullable"
        timestamp created_at
        timestamp updated_at
        timestamp deleted_at "soft delete"
    }

    examinations {
        bigint id PK
        bigint queue_id FK
        bigint doctor_id FK
        text complaint
        text diagnosis
        text treatment
        timestamp created_at
        timestamp updated_at
        timestamp deleted_at "soft delete"
    }

    medicines {
        bigint id PK
        string name UK
        int stock
        string unit
        decimal price "10,2"
        timestamp created_at
        timestamp updated_at
        timestamp deleted_at "soft delete"
    }

    prescription_items {
        bigint id PK
        bigint examination_id FK
        bigint medicine_id FK
        int quantity
        decimal price "10,2"
        string instruction
        timestamp created_at
        timestamp updated_at
        timestamp deleted_at "soft delete"
    }

    payments {
        bigint id PK
        bigint queue_id FK
        bigint examination_id FK "nullable"
        string transaction_number UK
        decimal registration_fee "10,2"
        decimal medicine_fee "10,2"
        decimal total_amount "10,2"
        string payment_method
        longtext payment_proof "nullable Base64"
        text qris_payload "nullable V2"
        timestamp qris_expires_at "nullable V2"
        string gateway_reference "nullable V2"
        enum status "pending|waiting_verification|paid|failed"
        timestamp paid_at "nullable"
        timestamp dispensed_at "nullable"
        timestamp created_at
        timestamp updated_at
        timestamp deleted_at "soft delete"
    }

    medicine_stock_logs {
        bigint id PK
        bigint medicine_id FK
        bigint user_id FK "nullable"
        bigint payment_id FK "nullable"
        enum type "in|out|adjustment"
        int quantity_change
        int stock_before
        int stock_after
        string notes "nullable"
        timestamp created_at
        timestamp updated_at
    }

    activity_logs {
        bigint id PK
        bigint user_id FK "nullable"
        string action
        string subject_type "nullable polymorphic"
        bigint subject_id "nullable polymorphic"
        text description
        json properties "nullable"
        string ip_address "nullable"
        timestamp created_at
    }

    settings {
        bigint id PK
        string key UK
        text value "nullable"
        timestamp created_at
        timestamp updated_at
    }

    puskesmas_profiles {
        bigint id PK
        string name
        text address
        string phone
        string email
        string logo_url "nullable"
        decimal latitude "10,8 nullable"
        decimal longitude "11,8 nullable"
        timestamp created_at
        timestamp updated_at
    }

    password_reset_otps {
        bigint id PK
        string email
        string otp_code
        timestamp expires_at
        timestamp created_at
        timestamp updated_at
    }
```

---

## 2. Ringkasan Relasi & Kardinalitas

| Relasi | Kardinalitas | Aturan Foreign Key (`ON DELETE`) | Keterangan |
| :--- | :---: | :--- | :--- |
| `users` → `patients` | `1 : 0..1` | `patients.user_id` (`CASCADE`) | User dengan role `patient` memiliki profil rekam medis |
| `users` → `doctors` | `1 : 0..1` | `doctors.user_id` (`CASCADE`) | User dengan role `doctor` memiliki profil dokter & STR |
| `polyclinics` → `doctors` | `1 : N` | `doctors.polyclinic_id` (`CASCADE`) | Satu poliklinik memiliki banyak dokter |
| `doctors` → `doctor_schedules` | `1 : N` | `doctor_schedules.doctor_id` (`CASCADE`) | Jadwal praktik mingguan dokter (unik per hari) |
| `doctors` → `doctor_leaves` | `1 : N` | `doctor_leaves.doctor_id` (`CASCADE`) | Riwayat tanggal cuti dokter |
| `patients` → `queues` | `1 : N` | `queues.patient_id` (`CASCADE`) | Riwayat pendaftaran antrean pasien |
| `polyclinics` → `queues` | `1 : N` | `queues.polyclinic_id` (`CASCADE`) | Antrean masuk ke poliklinik tertentu |
| `doctors` → `queues` | `1 : N` | `queues.doctor_id` (`CASCADE`) | Dokter yang dituju pada antrean |
| `doctor_schedules` → `queues` | `1 : N` | `queues.doctor_schedule_id` (nullable, indexed) | Referensi sesi jadwal praktik saat booking |
| `queues` → `examinations` | `1 : 0..1` | `examinations.queue_id` (`CASCADE`) | Hasil pemeriksaan medis dari satu kunjungan antrean |
| `doctors` → `examinations` | `1 : N` | `examinations.doctor_id` (`CASCADE`) | Dokter pemeriksa |
| `examinations` ↔ `medicines` | `M : N` | via `prescription_items` (`CASCADE`) | Daftar item obat, kuantitas, harga satuan, dan aturan pakai |
| `queues` → `payments` | `1 : 0..1` | `payments.queue_id` (`CASCADE`) | Tagihan layanan & obat dari satu antrean |
| `examinations` → `payments` | `1 : 0..1` | `payments.examination_id` (`SET NULL`) | Kaitan tagihan dengan pemeriksaan |
| `medicines` → `medicine_stock_logs` | `1 : N` | `medicine_stock_logs.medicine_id` (`CASCADE`) | Riwayat mutasi stok obat (`in`, `out`, `adjustment`) **[Baru di V2]** |
| `users` → `medicine_stock_logs` | `1 : N` | `medicine_stock_logs.user_id` (`SET NULL`) | Admin/Apoteker yang melakukan restock/dispense **[Baru di V2]** |
| `payments` → `medicine_stock_logs` | `1 : N` | `medicine_stock_logs.payment_id` (`SET NULL`) | Transaksi pembayaran pemicu pengurangan stok (*dispense*) **[Baru di V2]** |
| `users` → `activity_logs` | `1 : N` | `activity_logs.user_id` (`SET NULL`) | Aktor pengguna yang melakukan aksi sensitif **[Baru di V2]** |
| `activity_logs` → *(Model Apapun)* | Polimorfik | `subject_type`, `subject_id` (indexed) | Referensi entitas target audit trail **[Baru di V2]** |

---

## 3. Tabel Standalone (Konfigurasi & Utilitas)

1. **`clinic_holidays`** — Menyimpan daftar tanggal hari libur klinik (`holiday_date`, `description`) yang divalidasi saat booking antrean. Mendukung *soft delete*.
2. **`settings`** — Penyimpanan key-value konfigurasi sistem (`registration_fee`, `payment_expiry_hours`, `low_stock_threshold`, dll.).
3. **`puskesmas_profiles`** — Profil instansi Puskesmas (nama, alamat, kontak, logo, koordinat `latitude` & `longitude`).
4. **`password_reset_otps`** — Menyimpan kode OTP reset password ter-hash beserta `expires_at` per `email`.

---

## 4. Constraint Unik, Indeks Performa, & Soft Deletes

### Unique Constraints
- `users`: `email`, `national_id`
- `patients`: `medical_record_number`
- `polyclinics`: `code`
- `doctors`: `license_number`
- `medicines`: `name`
- `payments`: `transaction_number`
- `settings`: `key`
- `doctor_schedules`: composite `(doctor_id, day_of_week)` (`doc_id_day_unique`)
- `queues`: composite `(queue_number, date, polyclinic_id)` (`queues_number_date_poly_unique`)

### Composite & Performance Indexes (V2)
- `queues`:
  - `queues_poly_date_status_idx` pada `(polyclinic_id, date, status)`
  - `queues_doc_date_status_idx` pada `(doctor_id, date, status)`
  - `queues_pat_date_idx` pada `(patient_id, date)`
- `doctor_leaves`: `doc_leaves_id_date_idx` pada `(doctor_id, leave_date)`
- `payments`:
  - `payments_status_created_idx` pada `(status, created_at)`
  - `payments_status_dispensed_idx` pada `(status, dispensed_at)`
  - index pada `gateway_reference`
- `medicine_stock_logs`: `med_stock_logs_med_created_idx` pada `(medicine_id, created_at)`
- `activity_logs`: `activity_logs_subject_idx` pada `(subject_type, subject_id)`, plus index pada `action` dan `created_at`

### Modul dengan Soft Deletes (`deleted_at`)
Tersedia pada 12 tabel berikut (dan mendukung query `?only_trashed=1` + endpoint `POST /{resource}/{id}/restore` pada modul master/operasional):
`users`, `patients`, `polyclinics`, `doctors`, `doctor_schedules`, `doctor_leaves`, `clinic_holidays`, `queues`, `examinations`, `medicines`, `prescription_items`, dan `payments`.
