# Dokumentasi Integrasi Hybrid Laravel & OpenMRS — Self Service Medical Record

Dokumen ini menjelaskan arsitektur penyimpanan hybrid antara **PostgreSQL Laravel 13** dan **OpenMRS 2.4.2 REST API**, alur autentikasi & *consent*, *Automatic Patient Provisioning*, sinkronisasi demografis, pencatatan BMI & tekanan darah sebagai *Encounter* dan *Observation*, riwayat kalori makanan, riwayat kesehatan gabungan (*Self-Reported* vs *Clinical*), mekanisme antrean (*transactional outbox* & *reconciliation*), konfigurasi, serta hasil pengujian.

---

## 1. Arsitektur Hybrid Laravel dan OpenMRS

Aplikasi Android hanya berkomunikasi dengan Laravel REST API (`Android Application -> Laravel REST API -> OpenMRS REST API`). Kredensial OpenMRS hanya disimpan terenkripsi di backend Laravel dan tidak pernah terekspos ke client.

```mermaid
flowchart TD
    A["Android Native Kotlin"] -->|"REST API (Sanctum Bearer Token)"| B["Laravel 13 Backend"]
    B -->|"1. Auth, Profile, Consent, Mapping, Calorie History, Self-Reported History, Outbox Sync"| C[("PostgreSQL Laravel")]
    B -->|"2. Queue Worker (ProvisionOpenMrsPatientJob / SyncClinicalMeasurementsJob)"| D["OpenMRS 2.4.2 REST API (/ws/rest/v1)"]
    D -->|"Patient, Person, Encounter, Observation (Height, Weight, Systolic, Diastolic)"| E[("OpenMRS Clinical Database")]
    B -->|"3. GET /api/medical-history & GET /api/health-records/clinical"| D
```

---

## 2. Pembagian Tanggung Jawab Penyimpanan

| Domain Data | Sistem Penyimpanan Utama | Tabel / Resource | Keterangan |
|---|---|---|---|
| Akun Pengguna & Token | PostgreSQL Laravel | `users`, `personal_access_tokens`, `roles` | Autentikasi Laravel Sanctum; tidak membuat akun login OpenMRS per pengguna. |
| Profil Aplikasi & Consent | PostgreSQL Laravel | `users` (`openmrs_consent_at`) | Timestamp persetujuan eksplisit dari server (`now()`). |
| Mapping User <-> Patient | PostgreSQL Laravel | `openmrs_patient_links` | Mapping 1:1 antara `user_id` dan `patient_uuid` OpenMRS beserta status provisioning. |
| Identitas Klinis Pasien | OpenMRS 2.4.2 | `Patient` & `Person` (`/ws/rest/v1/patient`) | Dibuat otomatis setelah profil lengkap & consent diberikan; diupdate via `/ws/rest/v1/person/{uuid}`. |
| Pengukuran BMI & Tensi | Hybrid (Laravel + OpenMRS) | `health_records`, `clinical_record_syncs` -> OpenMRS `Encounter` + `Observation` | Laravel menghitung BMI & skrining tensi; tinggi, berat, sistolik, dan diastolik disinkronkan ke OpenMRS sebagai `Observation` dalam satu `Encounter`. |
| Estimasi Kalori Makanan | PostgreSQL Laravel & Private Disk | `calorie_estimations` & `storage/app/private/calorie-estimates` | Fitur pemantauan pola makan pribadi (`source = dummy`, `is_mock = true`); **tidak** dikirim ke OpenMRS. |
| Riwayat Kesehatan Self-Reported | PostgreSQL Laravel | `personal_medical_records` | Keluhan, penyakit, atau obat yang dilaporkan sendiri oleh pengguna (`source = self_reported`, `verification = patient_reported`). |
| Riwayat Pemeriksaan Klinis | OpenMRS 2.4.2 | `Encounter`, `Obs`, `Diagnosis`, `Order` | Dibaca secara *on-demand* (`GET`) dari OpenMRS (`source = openmrs`, `verification = clinical`), tidak diduplikasi permanen di Laravel. |
| Outbox & Audit Sinkronisasi | PostgreSQL Laravel | `clinical_record_syncs`, `integration_logs` | Menyimpan status sinkronisasi (`pending`, `processing`, `synced`, `failed`, `needs_reconciliation`, `voided`) dan UUID resource OpenMRS. |

---

## 3. Registrasi dan Login

1. **Registrasi (`POST /api/register` atau `POST /api/auth/google`)**:
   - Membuat akun pengguna di tabel `users` (`openmrs_consent_at = null`).
   - `PatientProvisioningService::initializeForRegisteredUser()` membuat baris `openmrs_patient_links` dengan `status = awaiting_profile` dan `link_source = self_created`.
   - Tidak memicu request HTTP ke OpenMRS pada saat registrasi maupun login.
2. **Verifikasi Email (`POST /api/email/verify`) & Login (`POST /api/login`)**:
   - Menerbitkan token Bearer Laravel Sanctum.
   - Login berulang tidak pernah membuat Patient baru di OpenMRS.

---

## 4. Patient Provisioning & Consent Flow

1. **Persetujuan Eksplisit (`openmrs_consent`)**:
   - Dikirim melalui `PUT /api/profile` atau `PATCH /api/profile` dengan field boolean murni `"openmrs_consent": true`.
   - Backend mencatat timestamp server pada `users.openmrs_consent_at = now()`.
   - Jika field `openmrs_consent` tidak dikirim pada update profil berikutnya, consent yang sudah ada tetap dipertahankan.
   - Jika `"openmrs_consent": false` dikirim, `openmrs_consent_at` diubah menjadi `null`, provisioning baru dihentikan, namun `patient_uuid` dan Patient di OpenMRS yang sudah terbentuk **tidak dihapus**.
2. **Pembuatan Patient Otomatis (`ProvisionOpenMrsPatientJob`)**:
   - Saat `name`, `gender` (`MALE`/`FEMALE`), `date_of_birth`, dan `openmrs_consent_at` lengkap, `PatientProvisioningService::evaluateAndSchedule()` menghasilkan identifier deterministik (`MR000001Y`), mengubah status ke `pending`, dan menjadwalkan `ProvisionOpenMrsPatientJob` (`afterCommit()`).
   - Job melakukan *pre-flight GET reconciliation* (`GET /ws/rest/v1/patient?identifier=...`), mengirim `POST /ws/rest/v1/patient`, menyimpan `patient_uuid`, dan mengubah status menjadi `linked`.
   - Saat status berubah menjadi `linked`, seluruh antrean pengukuran klinis (`clinical_record_syncs` berstatus `pending`) milik user tersebut otomatis dijadwalkan untuk disinkronkan ke OpenMRS.

---

## 5. Sinkronisasi Perubahan Profil Demografis

Ketika pengguna yang sudah berstatus `linked` (`patient_uuid` tersedia) memperbarui data demografis (`name`, `gender`, atau `date_of_birth`) pada `PUT/PATCH /api/profile`:
- Laravel memperbarui record `users` lokal.
- **Tidak pernah** membuat Patient baru di OpenMRS (`POST /ws/rest/v1/patient` tidak dipanggil).
- Jika `OPENMRS_PATIENT_SYNC_DEMOGRAPHICS=true`, `PatientProvisioningService` menjadwalkan [SyncOpenMrsPatientDemographicsJob](file:///d:/system/laragon/laragon/www/PAD/PAD_Self-Service-Medical-Record-BE/app/Jobs/SyncOpenMrsPatientDemographicsJob.php) yang memanggil `OpenMrsPatientService::updatePatientDemographics()` (`POST /ws/rest/v1/person/{patient_uuid}`) menggunakan `patient_uuid` yang sama.

---

## 6. Perhitungan BMI (Body Mass Index)

Perhitungan BMI dilakukan sepenuhnya oleh Laravel di [SelfAssessmentService.php](file:///d:/system/laragon/laragon/www/PAD/PAD_Self-Service-Medical-Record-BE/app/Services/SelfAssessmentService.php):
- Rumus: $\text{BMI} = \frac{\text{Berat Badan (kg)}}{(\text{Tinggi Badan (m)})^2}$
- Contoh: Tinggi `163 cm` ($1.63\text{ m}$), Berat `62 kg` $\rightarrow \text{BMI} = \frac{62}{1.63^2} = 23.3354... \rightarrow \mathbf{23.34}$ (`IDEAL`).
- Kategori BMI ditentukan dari nilai presisi penuh (*full-precision*) sebelum pembulatan 2 desimal:
  - `RENDAH`: $\text{BMI} < 18.5$
  - `IDEAL`: $18.5 \le \text{BMI} < 25.0$
  - `BERAT_BERLEBIH`: $\text{BMI} \ge 25.0$
- Setiap pengukuran disimpan sebagai baris baru (tidak pernah menimpa pengukuran sebelumnya).
- Perhitungan BMI historis selalu menggunakan pasangan tinggi dan berat badan dari sesi pengukuran/Encounter yang sama (tidak pernah mencampurkan tinggi badan dari tanggal yang berbeda).

---

## 7. Sinkronisasi Tinggi dan Berat Badan ke OpenMRS

Saat pengguna mencatat tinggi dan berat badan melalui `POST /api/health-records`:
1. Laravel menyimpan catatan di `health_records` dan membuat baris outbox di `clinical_record_syncs` (`record_type = bmi` atau `combined_vitals`, `sync_status = pending`).
2. [SyncClinicalMeasurementsJob](file:///d:/system/laragon/laragon/www/PAD/PAD_Self-Service-Medical-Record-BE/app/Jobs/SyncClinicalMeasurementsJob.php) memanggil [OpenMrsVitalSignsService](file:///d:/system/laragon/laragon/www/PAD/PAD_Self-Service-Medical-Record-BE/app/Services/OpenMrsVitalSignsService.php) untuk mengirim **satu Encounter** (`POST /ws/rest/v1/encounter`) yang memuat:
   - Observation Tinggi Badan (`concept = OPENMRS_CONCEPT_HEIGHT_UUID`, satuan `cm`).
   - Observation Berat Badan (`concept = OPENMRS_CONCEPT_WEIGHT_UUID`, satuan `kg`).
   - Jika `OPENMRS_CONCEPT_BMI_UUID` dikonfigurasi dengan UUID valid, nilai BMI juga disertakan sebagai Observation tambahan; jika tidak dikonfigurasi, sistem tidak mengarang UUID dan menghitung BMI dari pasangan tinggi & berat badan.
3. Setelah OpenMRS mengonfirmasi pembuatan (`HTTP 201`), `encounter_uuid` dan `observation_uuids` (`{"height": "<uuid>", "weight": "<uuid>"}`) disimpan ke `clinical_record_syncs` dan `sync_status` berubah menjadi `synced`.

---

## 8. Pencatatan Tekanan Darah ke OpenMRS

Saat pengguna mencatat tekanan darah sistolik dan diastolik (mis. `120/80 mmHg`) melalui `POST /api/health-records`:
1. Laravel memvalidasi nilai (`systolic`: `50..300`, `diastolic`: `30..200`, wajib berpasangan) dan menentukan skrining `warning_status` (`NORMAL`, `ATTENTION`, `URGENT`).
2. `OpenMrsVitalSignsService` membangun dua Observation terpisah di bawah **satu Encounter pemeriksaan yang sama**:
   - Observation Sistolik (`concept = OPENMRS_CONCEPT_SYSTOLIC_BP_UUID`, satuan `mmHg`).
   - Observation Diastolik (`concept = OPENMRS_CONCEPT_DIASTOLIC_BP_UUID`, satuan `mmHg`).
3. Jika pengguna menginput tinggi, berat, sistolik, dan diastolik sekaligus dalam satu sesi, keempat Observation tersebut dikelompokkan dalam **satu Encounter** (`record_type = combined_vitals`).
4. Jika pengguna menghapus catatan pengukuran yang salah (`DELETE /api/health-records/{id}`), sistem melakukan soft-void pada Encounter OpenMRS (`DELETE /ws/rest/v1/encounter/{encounter_uuid}` tanpa `purge=true`) dan mempertahankan baris audit di `clinical_record_syncs` dengan `sync_status = voided`.

---

## 9. Penyimpanan Kalori Makanan

Fitur estimasi kalori dari foto makanan dikelola sepenuhnya di Laravel ([CalorieEstimationController.php](file:///d:/system/laragon/laragon/www/PAD/PAD_Self-Service-Medical-Record-BE/app/Http/Controllers/Api/CalorieEstimationController.php) & [CalorieEstimation.php](file:///d:/system/laragon/laragon/www/PAD/PAD_Self-Service-Medical-Record-BE/app/Models/CalorieEstimation.php)):
- File foto makanan divalidasi (`jpeg,jpg,png,webp`, maks `5 MB`) dan disimpan di **storage privat** (`storage/app/private/calorie-estimates/<uuid>.jpg`). Database hanya menyimpan storage path (`image_path`), bukan binary blob.
- Foto hanya dapat diakses melalui *temporary signed URL* (`/api/calorie-estimation/image/{filename}`).
- Riwayat makanan disimpan di tabel `calorie_estimations` dengan penanda `source = "dummy"` dan `is_mock = true`.
- Pengguna hanya dapat melihat, mengubah (`food_name`, `notes`, `recorded_at`), atau menghapus riwayat makanannya sendiri.
- **Tidak pernah** mengirim request atau membuat Encounter/Observation di OpenMRS.

---

## 10. Riwayat Kesehatan Self-Reported

Disimpan di tabel `personal_medical_records` ([PersonalMedicalRecord.php](file:///d:/system/laragon/laragon/www/PAD/PAD_Self-Service-Medical-Record-BE/app/Models/PersonalMedicalRecord.php)):
- Mencakup tanggal kejadian (`visit_date`), nama fasilitas/lokasi (`facility_name`), jenis riwayat (`record_type`: `visit_note`, `diagnosis`, `symptom`, `medication_history`), keluhan (`complaint`), kondisi/penyakit yang dilaporkan pengguna (`reported_condition`), obat yang dilaporkan pengguna (`medications`), dan catatan (`notes`).
- Pada tampilan riwayat gabungan, data ini selalu diberi label `source = "self_reported"`, `verification = "patient_reported"`, dan `diagnosis = null` agar tidak pernah disalahartikan sebagai diagnosis medis atau resep dokter yang terkonfirmasi klinis.

---

## 11. Riwayat Klinis OpenMRS

Dibaca secara *read-only* (`GET /ws/rest/v1/encounter?patient=<patient_uuid>&v=full`) melalui `OpenMrsService::getPatientEncounters()`:
- Mengekstrak diagnosis klinis (`encounter.diagnoses` atau observation diagnosis), keluhan dalam pemeriksaan (`observations`), serta obat resep (`orders` bertipe `drugorder`).
- Kondisi aktual server OpenMRS 2.4.2 yang pernah diaudit:
  - Katalog `/ws/rest/v1/drug` saat ini masih kosong (`0` item).
  - Endpoint standalone `/ws/rest/v1/diagnosis` tidak digunakan karena pada instalasi OpenMRS 2.4.2 diagnosis berada di dalam struktur `encounter` (`encounter.diagnoses` / `encounter.obs`).
- Seluruh data klinis yang berasal dari OpenMRS diberi label `source = "openmrs"` dan `verification = "clinical"`.

---

## 12. Penggabungan Riwayat Kesehatan (`GET /api/medical-history`)

Endpoint `GET /api/medical-history` ([MedicalRecordController::combinedHistory()](file:///d:/system/laragon/laragon/www/PAD/PAD_Self-Service-Medical-Record-BE/app/Http/Controllers/Api/MedicalRecordController.php#L86-L220)) menggabungkan:
1. Riwayat klinis dari OpenMRS (`source: "openmrs"`, `verification: "clinical"`).
2. Riwayat mandiri dari PostgreSQL Laravel (`source: "self_reported"`, `verification: "patient_reported"`).

Aturan penggabungan:
- Diurutkan berdasarkan tanggal (`recorded_at`) dari yang terbaru (*descending*) dan mendukung pagination (`page`, `per_page`) serta filter `?source=all|openmrs|self_reported`.
- **Penanganan Kegagalan Sumber Data**: Apabila server OpenMRS mati/timeout/belum dikonfigurasi pada permintaan gabungan (`source=all`), pengguna tetap dapat mengakses catatan `self_reported` miliknya (`HTTP 200 OK`) dengan metadata `meta.is_partial = true`, `meta.clinical_status = "unavailable"`, dan `meta.source_status.openmrs = "unavailable"`. Apabila klien meminta khusus `?source=openmrs` saja dan OpenMRS gagal, endpoint mengembalikan **HTTP 503 Service Unavailable**.
- Endpoint legacy `GET /api/medical-records` (khusus OpenMRS) dan `GET /api/personal-medical-records` (khusus mandiri) tetap dipertahankan 100% untuk kompatibilitas aplikasi Android.

---

## 13. Mekanisme Queue, Outbox, dan Rekonsiliasi Transaksi Terdistribusi

Tabel outbox `clinical_record_syncs` menggunakan state machine:
- `pending`: Tercatat di database lokal, menunggu eksekusi `SyncClinicalMeasurementsJob`.
- `processing`: Job telah mengklaim baris di bawah row lock (`SELECT ... FOR UPDATE`).
- `synced`: OpenMRS telah mengonfirmasi penyimpanan (melalui `POST 201` atau rekonsiliasi `GET`) di mana `encounter_uuid` dan seluruh `observation_uuids` wajib telah terkonfirmasi.
- `needs_reconciliation`: Status rekonsiliasi ketika terjadi ketidakpastian jaringan atau kegagalan parsial antara PostgreSQL dan OpenMRS (`void_in_progress`, `void_timeout_needs_reconciliation`, `void_confirmed_local_pending`, `local_commit_failed_after_void`, `queue_dispatch_failed`, `connection_failed`, `invalid_response`). Memblokir `POST` ulang otomatis agar tidak terjadi duplikasi Encounter.
- `failed`: Kegagalan definitif sebelum resource dibuat (`vital_signs_not_enabled`, `vital_signs_config_incomplete`, `vital_signs_provider_invalid`, `http_401`, `http_422`).
- `voided`: Pengukuran dihapus/dikoreksi oleh pengguna dan Encounter terkait telah di-void di OpenMRS (`DELETE /ws/rest/v1/encounter/{uuid}?reason=...`).

### Protokol Two-Phase Outbox Intent pada `PUT/PATCH` dan `DELETE` `HealthRecord`:
1. **Tahap 1 (Pre-Void Intent Commit)**: Sebelum mengirim `DELETE` ke OpenMRS, Laravel menyimpan intent `_reconciliation` (`operation`, `void_reason`, `target_attributes`, `revision_idempotency_key`) dan mengubah `sync_status` menjadi `needs_reconciliation` (`last_error_code = 'void_in_progress'`) dengan mempertahankan `encounter_uuid` lama.
2. **Tahap 2 (Remote Void & Verifikasi Timeout)**: Mengirim `DELETE /ws/rest/v1/encounter/{uuid}?reason=...` (tanpa `purge=true`). Jika mengalami timeout/5xx, sistem memeriksa `GET /ws/rest/v1/encounter/{uuid}?v=custom:(uuid,voided)`:
   - Bila `voided === false` (Encounter masih aktif), status lokal dikembalikan ke `synced` dan perubahan dibatalkan (`HTTP 503`).
   - Bila `GET` juga gagal/timeout, status tetap `needs_reconciliation` (`void_timeout_needs_reconciliation`) tanpa mengklaim data lama masih aktif di OpenMRS.
   - Bila `voided === true`, void dianggap terkonfirmasi dan berlanjut ke Tahap 3.
3. **Tahap 3 (Commit Lokal & Antrean Revisi)**: Mencatat `remote_void_confirmed = true`, menjalankan update/delete lokal di PostgreSQL, menandai baris lama `voided`, serta menjadwalkan baris revisi baru (`health-record-{id}-rev-{n}`). Bila commit lokal gagal setelah void berhasil, status tetap `needs_reconciliation` (`local_commit_failed_after_void`); bila dispatch queue gagal, baris revisi ditandai `needs_reconciliation` (`queue_dispatch_failed`).
4. **Tahap 4 (Recovery Deterministik via GET)**: `OpenMrsVitalSignsService::reconcileClinicalRecordSync()` (atau `php artisan openmrs:provisioning-status --recover`) memverifikasi status Encounter lama dan revisi baru via `GET` terlebih dahulu sehingga tidak pernah membuat Encounter duplikat.

---

## 14. Konfigurasi yang Dibutuhkan

Pada [config/services.php](file:///d:/system/laragon/laragon/www/PAD/PAD_Self-Service-Medical-Record-BE/config/services.php):

```ini
# Koneksi & Keamanan SSRF OpenMRS
OPENMRS_ALLOWED_HOSTS=openmrs.varguard.id
OPENMRS_ENFORCE_HTTPS=true
OPENMRS_STRICT_SSRF=true

# Automatic Patient Provisioning (Default: false)
OPENMRS_PATIENT_PROVISIONING_ENABLED=false
OPENMRS_PATIENT_SYNC_DEMOGRAPHICS=false
OPENMRS_PATIENT_IDENTIFIER_TYPE_UUID=
OPENMRS_PATIENT_IDENTIFIER_LOCATION_UUID=
OPENMRS_PATIENT_IDENTIFIER_PREFIX=MR
OPENMRS_PATIENT_IDENTIFIER_CHECK_DIGIT=luhn_mod30
OPENMRS_PATIENT_PROVISIONING_QUEUE=default

# Vital Signs Encounter & Observation Sync (Default: false)
OPENMRS_VITAL_SIGNS_SYNC_ENABLED=false
OPENMRS_VITALS_ENCOUNTER_TYPE_UUID=
OPENMRS_VITALS_LOCATION_UUID=
OPENMRS_VITALS_REQUIRE_PROVIDER=false
OPENMRS_VITALS_PROVIDER_UUID=
OPENMRS_VITALS_ENCOUNTER_ROLE_UUID=
OPENMRS_CONCEPT_HEIGHT_UUID=
OPENMRS_CONCEPT_WEIGHT_UUID=
OPENMRS_CONCEPT_BMI_UUID=
OPENMRS_CONCEPT_SYSTOLIC_BP_UUID=
OPENMRS_CONCEPT_DIASTOLIC_BP_UUID=
OPENMRS_VITAL_SIGNS_QUEUE=default
```

---

## 15. Daftar Endpoint API Android

### Authentication & Profile
- `POST /api/register` — Registrasi akun baru & inisialisasi `openmrs_patient_links` (`awaiting_profile`).
- `POST /api/email/verify` — Verifikasi kode OTP email.
- `POST /api/login` — Login email/password (Sanctum Bearer token).
- `POST /api/auth/google` — Login/registrasi Google ID Token.
- `POST /api/logout` — Revoke token aktif.
- `GET /api/me` — Ambil profil pengguna aktif.
- `PUT|PATCH /api/profile` — Update profil demografis & persetujuan integrasi (`openmrs_consent: true|false`).
- `GET /api/profile/openmrs-status` — Lihat status consent dan provisioning Patient OpenMRS pengguna.
- `POST /api/profile/photo` & `DELETE /api/profile/photo` — Kelola foto profil.

### BMI & Vital Signs
- `POST /api/health-records` — Input tinggi, berat, dan/atau tekanan darah (menghitung BMI & skrining tensi, serta menjadwalkan sinkronisasi Encounter & Observation ke OpenMRS).
- `GET /api/health-records` — Riwayat pengukuran lokal beserta relasi `clinical_record_sync`.
- `GET /api/health-records/clinical` — Riwayat BMI & tekanan darah yang dibaca langsung dari Encounter/Observation OpenMRS (BMI dihitung dari pasangan tinggi & berat dalam Encounter yang sama).
- `GET /api/health-records/sync-status` — Daftar status antrean sinkronisasi `clinical_record_syncs` milik pengguna.
- `GET /api/health-records/{healthRecordId}`, `PUT|PATCH /api/health-records/{healthRecordId}`, `DELETE /api/health-records/{healthRecordId}` — Detail, pembaruan, dan penghapusan (disertai soft-void Encounter OpenMRS).
- `GET /api/dashboard` — Ringkasan BMI terakhir, tekanan darah terakhir, dan grafik tren.

### Food Calories
- `POST /api/calorie-estimation` — Upload foto makanan, hitung estimasi kalori dummy (`source = dummy`), dan simpan riwayat ke PostgreSQL Laravel.
- `GET /api/calorie-estimation` — Daftar riwayat makanan & estimasi kalori milik pengguna.
- `GET /api/calorie-estimation/{calorieEstimationId}` — Detail catatan makanan milik pengguna.
- `PUT|PATCH /api/calorie-estimation/{calorieEstimationId}` — Perbarui nama makanan / catatan pada riwayat kalori.
- `DELETE /api/calorie-estimation/{calorieEstimationId}` — Hapus catatan riwayat kalori beserta file foto privatnya.
- `GET /api/calorie-estimation/image/{filename}` — Akses gambar makanan via *signed URL*.

### Medical History
- `GET /api/medical-history` — Riwayat kesehatan gabungan (`openmrs` clinical + `self_reported` patient_reported) terurut tanggal dengan label sumber dan verifikasi yang tegas.
- `GET /api/medical-records` — Riwayat kunjungan klinis khusus dari OpenMRS (`source = OPENMRS`).
- `GET|POST /api/personal-medical-records` & `GET|PUT|PATCH|DELETE /api/personal-medical-records/{id}` — CRUD catatan kesehatan yang dilaporkan sendiri oleh pengguna.

---

## 16. Cara Menjalankan Queue Worker & Audit Status

```powershell
# Periksa kesiapan konfigurasi serta jumlah antrean provisioning & clinical sync
php artisan openmrs:provisioning-status

# Jalankan queue worker untuk memproses ProvisionOpenMrsPatientJob, SyncOpenMrsPatientDemographicsJob, dan SyncClinicalMeasurementsJob
php artisan queue:work --queue=default --tries=1

# Jalankan recovery berbasis rekonsiliasi GET jika terdapat record needs_reconciliation atau stale provisioning
php artisan openmrs:provisioning-status --recover --stale-minutes=10
```

---

## 17. Cara Menjalankan Automated Test

```powershell
# Jalankan test integrasi hybrid OpenMRS (BMI, BP, Encounter/Obs, Profile Sync, Calorie History, Unified Medical History)
php artisan test tests/Feature/OpenMrsHybridIntegrationTest.php --compact

# Jalankan test patient provisioning & consent
php artisan test tests/Feature/OpenMrsPatientProvisioningTest.php --compact

# Jalankan seluruh test suite
php artisan test --compact
```

---

## 18. Status Fitur dan Blocker Konfigurasi

| Fitur | Status Implementasi Kode | Status Automated Test (Mock/Fake) | Status Verifikasi Live Server OpenMRS | Keterangan / Blocker Live Server |
|---|---|---|---|---|
| Registrasi, Login, Profil & Explicit Consent (`openmrs_consent`) | **Selesai** | **Lulus** | Belum diverifikasi live | Siap digunakan. |
| Automatic Patient Provisioning (`openmrs_patient_links`) | **Selesai** | **Lulus** | Terhambat konfigurasi | Membutuhkan pengisian `openmrs_configs` lokal & `OPENMRS_PATIENT_IDENTIFIER_TYPE_UUID`. Menyimpan `patient_uuid` dan `person_uuid` secara terpisah. |
| Sinkronisasi Perubahan Demografis ke Person OpenMRS | **Selesai** | **Lulus** | Terhambat konfigurasi | Memverifikasi `person_uuid` dari representasi Patient OpenMRS dan memperbarui `POST /ws/rest/v1/person/{person_uuid}` tanpa membuat Patient baru. |
| Perhitungan BMI & Skrining Tekanan Darah di Laravel | **Selesai** | **Lulus** | N/A (Lokal Laravel) | Berjalan penuh. |
| Sinkronisasi Tinggi, Berat, Sistolik, Diastolik ke Encounter & Observation OpenMRS | **Selesai** | **Lulus** | Terhambat metadata UUID | Memvalidasi `encounter_type_uuid`, `location_uuid`, pasangan `provider_uuid`+`encounter_role_uuid` (jika dikonfigurasi), Concept UUID, serta mengonfirmasi seluruh `observation_uuids` sebelum menandai `synced`. |
| Update & Delete `HealthRecord` Tersinkron (`PUT/PATCH/DELETE /api/health-records/{id}`) | **Selesai** | **Lulus** | Terhambat metadata UUID | Melakukan soft-void Encounter lama di OpenMRS terlebih dahulu, membatalkan perubahan (`503`) jika void gagal agar data tidak hilang/desinkron, dan membuat revisi sinkronisasi baru saat update. |
| Riwayat BMI & Tensi Klinis dari OpenMRS (`GET /api/health-records/clinical`) | **Selesai** | **Lulus** | Terhambat metadata UUID | Memasangkan tinggi & berat hanya dari Encounter yang sama. |
| Estimasi Kalori Foto Makanan & Riwayat CRUD di Laravel | **Selesai** | **Lulus** | N/A (Lokal Laravel) | Tersimpan di PostgreSQL & private disk (`source = dummy`), tidak dikirim ke OpenMRS. |
| Riwayat Kesehatan Self-Reported & Gabungan (`GET /api/medical-history`) | **Selesai** | **Lulus** | Terhambat koneksi live | Memisahkan `openmrs` (`clinical`) vs `self_reported` (`patient_reported`), dan tetap menyajikan data `self_reported` sebagai partial response (`meta.is_partial = true`, `source_status.openmrs = 'unavailable'`) ketika OpenMRS gagal. |
