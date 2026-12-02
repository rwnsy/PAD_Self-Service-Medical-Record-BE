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
   - Saat `name`, `gender` (`MALE`/`FEMALE`), `date_of_birth`, dan `openmrs_consent_at` lengkap, `PatientProvisioningService::evaluateAndSchedule()` menghasilkan identifier deterministik (mis. `MR000001N` dengan algoritma `luhn_mod30`), mengubah status ke `pending`, dan menjadwalkan `ProvisionOpenMrsPatientJob` (`afterCommit()`).
   - Pada Tahap 2, Job memvalidasi prasyarat konfigurasi lokal (`OpenMrsPatientService::validateProvisioningPrerequisites()`), termasuk memastikan `OPENMRS_PATIENT_PROVISIONING_ENABLED=true`, `OPENMRS_PATIENT_IDENTIFIER_TYPE_UUID` valid, dan **`OPENMRS_PATIENT_IDENTIFIER_LOCATION_UUID` wajib terisi UUID valid**. Jika `OPENMRS_PATIENT_IDENTIFIER_LOCATION_UUID` kosong atau tidak valid, Job langsung berhenti dengan `status = failed` dan `last_error_code = provisioning_config_incomplete` tanpa mengirim request HTTP ke OpenMRS.
   - Jika prasyarat valid, Job melakukan *pre-flight GET reconciliation* (`GET /ws/rest/v1/patient?identifier=...`), mengirim `POST /ws/rest/v1/patient`, menyimpan `patient_uuid` (serta `person_uuid` bila tersedia pada representasi), dan mengubah status menjadi `linked`.
   - Saat status berubah menjadi `linked`, seluruh antrean pengukuran klinis (`clinical_record_syncs` berstatus `pending`) milik user tersebut otomatis dijadwalkan untuk disinkronkan ke OpenMRS (apabila `OPENMRS_VITAL_SIGNS_SYNC_ENABLED=true`).

### 4.1 Bentuk Payload Final `POST /ws/rest/v1/patient` & Aturan Tipe Identifier `"OpenMRS ID"`

```json
{
  "person": {
    "names": [
      {
        "givenName": "<kata depan / seluruh kata sebelum kata terakhir, atau nama tunggal>",
        "familyName": "<kata terakhir, atau '-' jika nama hanya satu kata>"
      }
    ],
    "gender": "<'M' | 'F'>",
    "birthdate": "<YYYY-MM-DD>"
  },
  "identifiers": [
    {
      "identifier": "<PREFIX + 6-digit link_id + check digit Luhn Mod-30, mis. MR000001N>",
      "identifierType": "05a29f94-c0ed-11e2-94be-8c13b969e334",
      "preferred": true,
      "location": "<UUID Location wajib dari OPENMRS_PATIENT_IDENTIFIER_LOCATION_UUID>"
    }
  ]
}
```

- **Kewajiban `identifiers[0].location` pada Tipe Identifier `"OpenMRS ID"` (`05a29f94-c0ed-11e2-94be-8c13b969e334`)** (*Verified against OpenMRS server*):
  - Pada server OpenMRS 2.4.2 uji, tipe identifier `"OpenMRS ID"` memiliki `locationBehavior = null` (default OpenMRS Core: `LocationBehavior.REQUIRED`) dan validator `org.openmrs.module.idgen.validator.LuhnMod30IdentifierValidator`.
  - Berdasarkan uji manual 3 varian payload terhadap server OpenMRS (*Verified against OpenMRS server*):
    1. Varian A (tanpa `identifiers[0].location`, tanpa `names[0].preferred`) → dijawab **HTTP 500** (bukan HTTP 400) dan pasien tidak terbentuk (`GET /ws/rest/v1/patient?identifier=...` mengembalikan `0` hasil).
    2. Varian B (dengan `names[0].preferred = true`, tanpa `identifiers[0].location`) → dijawab **HTTP 500** dan pasien tidak terbentuk (`0` hasil).
    3. Varian C (dengan `identifiers[0].location` berisi UUID Location valid) → dijawab **HTTP 201 Created** dan pasien terbentuk di server.
  - Oleh karena itu, **`OPENMRS_PATIENT_IDENTIFIER_LOCATION_UUID` bersifat wajib** dan selalu dikirim pada `identifiers[0].location`.
- **Aturan Pemecahan Nama Satu Kata (`splitPersonName`)** (*Verified against OpenMRS server*):
  - Jika nama pengguna di Laravel hanya terdiri dari satu kata (mis. `"Nama"`), aplikasi mengirim `givenName: "Nama"` dan `familyName: "-"`.
  - Payload ini diterima oleh server OpenMRS 2.4.2 dan pasien ditampilkan sebagai `"Nama -"` pada UI OpenMRS (*Verified against OpenMRS server*).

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

### 8.1 Metadata Tanda Vital & Hasil Uji Payload `POST /ws/rest/v1/encounter`
- **Metadata tanda vital** (*Verified against OpenMRS server*): Encounter type `Vitals`, location, provider, encounter role, serta 4 concept bertipe `Numeric` (tinggi, berat, sistolik, diastolik; dengan sistolik dan diastolik memiliki `allowDecimal = false`) telah terverifikasi pada server OpenMRS uji.
- **Bentuk payload & hasil uji Varian A** (*Verified against OpenMRS server*):
  - `OpenMrsVitalSignsService::buildEncounterPayload()` (`app/Services/OpenMrsVitalSignsService.php:329-413`) menormalkan UUID ke huruf kecil dan tidak menyertakan `encounterProviders` ketika `OPENMRS_VITALS_REQUIRE_PROVIDER=false` serta `provider_uuid`/`encounter_role_uuid` kosong.
  - Uji `POST /ws/rest/v1/encounter` **Varian A** (mengikuti struktur kode, UUID huruf kecil, tanpa `encounterProviders`) menghasilkan **HTTP 201** dengan **4 `obs`** (*Verified against OpenMRS server*).
  - Varian B dan C tidak diuji. Provider tidak wajib diisi dan server menerima UUID huruf kecil.

### 8.2 Hasil Verifikasi End-to-End Vital Signs & Koreksi (`PATCH`)
- **End-to-end Laravel pada user non-admin `linked`** (*Verified by local execution*): eksekusi `SyncClinicalMeasurementsJob` (`app/Jobs/SyncClinicalMeasurementsJob.php:39-194`) mengubah baris `clinical_record_syncs` menjadi `synced` dengan `attempt_count = 1`, mencatat `encounter_uuid` serta 4 `observation_uuids`, dan mengosongkan tabel `jobs`.
- **Verifikasi Encounter hasil Laravel di server** (*Verified against OpenMRS server*): `GET /ws/rest/v1/encounter/<uuid>` mengembalikan `voided = false`, tipe `Vitals`, dan 4 `obs` (tinggi, berat, sistolik, diastolik) dengan nilai sesuai input.
- **Edit pengukuran (`PATCH /api/health-records/{id}`) saat flag menyala**:
  - Database lokal: pengguna mengamati baris `clinical_record_syncs` lama berstatus `voided` dan baris revisi berstatus `synced` (*Verified by local execution*, pengamatan pengguna).
  - Status `voided` pada Encounter lama di server OpenMRS: *Not yet verified*.
- **Idempotensi live saat job diulang (tanpa Encounter dobel)**: *Not yet verified* pada server OpenMRS live (baru diuji menggunakan `Http::fake`, *Verified by automated test*).

### 8.3 Input Terpisah (BMI-Only / BP-Only) & Widget Dashboard OpenMRS
- **BMI-only dan BP-only**: `POST /api/health-records` (`app/Http/Requests/StoreHealthRecordRequest.php:37-61`, `app/Http/Controllers/Api/HealthRecordController.php:64-98`) menerima input BMI saja (`height` + `weight`) maupun tekanan darah saja (`systolic` + `diastolic`). Apabila pengguna mengirim BMI dan tekanan darah pada dua request terpisah, sistem menghasilkan **dua `Encounter` terpisah** (`record_type = bmi` dan `record_type = blood_pressure`). Verifikasi live terhadap pola dua Encounter terpisah ini: *Not yet verified*.
- **Widget dashboard OpenMRS (*Latest Observations* / *Vitals*)**: teramati kosong untuk sebagian pasien; penyebab pastinya *Not yet verified*.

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
OPENMRS_PATIENT_IDENTIFIER_TYPE_UUID=05a29f94-c0ed-11e2-94be-8c13b969e334
# WAJIB diisi UUID Location yang valid dari OpenMRS (Administration > Manage Locations)
OPENMRS_PATIENT_IDENTIFIER_LOCATION_UUID=
OPENMRS_PATIENT_IDENTIFIER_PREFIX=MR
OPENMRS_PATIENT_IDENTIFIER_CHECK_DIGIT=luhn_mod30
OPENMRS_PATIENT_PROVISIONING_QUEUE=openmrs-provisioning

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

### 14.1 Cara Memilih `OPENMRS_PATIENT_IDENTIFIER_LOCATION_UUID` dan Perilaku `readiness`
- **Cara memilih Location UUID yang tepat**:
  - Buka UI OpenMRS sebagai administrator melalui menu **Administration > Manage Locations** (atau **Configure Metadata > Manage Locations**), lalu pilih lokasi fasilitas/klinik yang sesuai untuk pendaftaran pasien mandiri dan salin **UUID**-nya.
  - **Jangan** memilih sembarang location pertama dari hasil `GET /ws/rest/v1/location?limit=1` untuk konfigurasi tetap aplikasi tanpa memastikan lokasi tersebut memang diperuntukkan bagi identifier pasien.
- **Validasi & Perilaku `readiness`**:
  - `OPENMRS_PATIENT_IDENTIFIER_LOCATION_UUID` wajib berupa UUID yang valid.
  - Jika kosong: `php artisan openmrs:provisioning-status` menampilkan `identifier_location_uuid: MISSING (required)` dan `readiness: NOT READY` dengan alasan `- OPENMRS_PATIENT_IDENTIFIER_LOCATION_UUID is required`.
  - Jika terisi nilai yang bukan format UUID: menampilkan `identifier_location_uuid: INVALID UUID` dan `readiness: NOT READY` dengan alasan `- OPENMRS_PATIENT_IDENTIFIER_LOCATION_UUID is not a valid UUID`.
  - Apabila `ProvisionOpenMrsPatientJob` tetap berjalan ketika variabel ini kosong atau tidak valid, Job langsung berhenti pada Tahap 2 dengan `status = failed` dan `last_error_code = provisioning_config_incomplete` tanpa membuat request HTTP ke OpenMRS.

### 14.2 Konfigurasi Koneksi OpenMRS melalui Admin API
- **Autentikasi**: menggunakan HTTP **Basic Auth (`username` dan `password`)**, bukan API key (`app/Http/Controllers/Api/Admin/AdminOpenMrsController.php:53-56,189-225`).
- **Port & URL**: nomor port non-standar disertakan langsung di dalam `endpoint_url` (validasi SSRF oleh `OpenMrsUrlValidator`).
- **Keamanan respons & pembaruan status**:
  - `GET /api/admin/openmrs/config` tidak pernah mengembalikan `credential`/`password` (`app/Http/Controllers/Api/Admin/AdminOpenMrsController.php:35-43`).
  - `PUT /api/admin/openmrs/config` tetap mewajibkan `credential.username` dan `credential.password` (`app/Http/Requests/Admin/UpdateOpenMrsConfigRequest.php:24-26`). Untuk mengubah status aktif/nonaktif tanpa mengirim ulang password, gunakan `PATCH /api/admin/openmrs/config/status` (`{is_active}`).
- **Uji koneksi**: `POST /api/admin/openmrs/test-connection` selalu menguji konfigurasi aktif yang tersimpan pada tabel `openmrs_configs` (`app/Http/Controllers/Api/Admin/AdminOpenMrsController.php:176-225`), bukan kredensial ad-hoc dari body request. Sejak commit `dac8bf9`, endpoint ini juga menolak `credential` yang tidak lengkap atau kosong (`username` kosong/whitespace, `password` kosong, JSON tidak valid, atau gagal dekripsi) dengan HTTP `422` tanpa mengirim request HTTP ke OpenMRS (`app/Http/Controllers/Api/Admin/AdminOpenMrsController.php:189-197,313-337`, *Verified by automated test*).

---

## 15. Daftar Endpoint API Android & Admin

### Authentication & Profile
- `POST /api/register` — Registrasi akun baru & inisialisasi `openmrs_patient_links` (`awaiting_profile`).
- `POST /api/email/verify` — Verifikasi kode OTP email.
- `POST /api/email/resend-code` — Kirim ulang kode OTP verifikasi email (`routes/api.php:28`).
- `POST /api/login` — Login email/password (`throttle:login`, 5/menit; Sanctum Bearer token).
- `POST /api/password/forgot` — Minta kode OTP lupa kata sandi (`routes/api.php:30`).
- `POST /api/password/verify-code` — Verifikasi kode OTP lupa kata sandi untuk memperoleh `reset_token` (`routes/api.php:31`).
- `POST /api/password/reset` — Atur ulang kata sandi menggunakan `reset_token` (`routes/api.php:32`).
- `POST /api/auth/google` — Login/registrasi Google ID Token.
- `POST /api/logout` — Revoke token aktif.
- `GET /api/me` — Ambil profil pengguna aktif (menampilkan `phone` terdekripsi hanya kepada pemilik akun; `app/Http/Controllers/Api/AuthController.php:285-291`).
- `PUT|PATCH /api/profile` — Update profil demografis, nomor `phone` Indonesia (terenkripsi di DB, tampil hanya di `/api/me` dan `/api/profile`; `app/Http/Controllers/Api/ProfileController.php:79-87`), serta persetujuan integrasi (`openmrs_consent: true|false`).
- `PUT /api/profile/password` — Ubah kata sandi akun lokal (`throttle:password-change`, 5/menit; mencabut token lain, menolak akun Google-only; `routes/api.php:39-40`).
- `GET /api/profile/openmrs-status` — Lihat status consent dan provisioning Patient OpenMRS pengguna.
- `POST /api/profile/photo` & `DELETE /api/profile/photo` — Kelola foto profil.
- **Aturan OTP & Rate Limit**:
  - Masa berlaku OTP **10 menit**, maksimal **5 percobaan** salah sebelum diinvalidasi, dan **cooldown kirim ulang 60 detik** (`app/Services/VerificationCodeService.php:19-35`).
  - Middleware `throttle` HTTP saat ini **belum ada** pada `POST /api/email/verify`, `POST /api/password/verify-code`, `POST /api/password/reset`, `POST /api/register`, dan `POST /api/auth/google` (`routes/api.php:26-33`).

### Admin Management & OpenMRS
- `GET /api/admin/users` — Daftar pengguna terpaginasi tanpa PII (`phone`/`nik` tetap tersembunyi) disertai ringkasan global `data.summary: {total, active, inactive}` (`app/Http/Controllers/Api/Admin/AdminUserController.php:46-63`).
- `POST /api/admin/users` — Buat akun baru (`USER`/`ADMIN`) terverifikasi langsung (`routes/api.php:69`); `password_confirmation` wajib (`app/Http/Requests/Admin/StoreAdminUserRequest.php:31-32`). Baris `openmrs_patient_links` hanya diinisialisasi untuk role `USER` (berstatus `awaiting_profile` bila demografis belum lengkap, atau `awaiting_consent` bila `name`, `gender`, dan `date_of_birth` sudah terisi) dan **tidak** dibuat untuk role `ADMIN` (`app/Http/Controllers/Api/Admin/AdminUserController.php:95-104`, `app/Services/PatientProvisioningService.php:416-427`, *Verified by automated test*).
- `GET /api/admin/openmrs/config` & `PUT /api/admin/openmrs/config` — Baca (tanpa password) & simpan konfigurasi OpenMRS (`routes/api.php:88-89`).
- `PATCH /api/admin/openmrs/config/status` — Aktifkan/nonaktifkan konfigurasi OpenMRS tanpa mengirim ulang password, tetap menjalankan validasi SSRF & kelengkapan credential saat aktivasi (`routes/api.php:90`).
- `POST /api/admin/openmrs/test-connection` — Uji koneksi konfigurasi tersimpan (`throttle:admin-test-connection`, `routes/api.php:91-92`).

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

## 16. Cara Menjalankan Queue Worker, Audit Status, dan Prosedur Pemulihan (`needs_reconciliation`)

```powershell
# 1. Bersihkan cache config setiap kali mengubah .env, lalu periksa readiness (harus READY)
php artisan config:clear
php artisan openmrs:provisioning-status

# 2. Jalankan queue worker terisolasi khusus antrean provisioning pasien
php artisan queue:work --queue=openmrs-provisioning --tries=1
```

### 16.1 Prosedur Pemulihan Record `needs_reconciliation`
Apabila terdapat baris `openmrs_patient_links` berstatus `needs_reconciliation` (misalnya akibat kegagalan `http_500` saat `OPENMRS_PATIENT_IDENTIFIER_LOCATION_UUID` belum diisi):
1. **Rekonsiliasi `GET` tanpa menjadwalkan ulang (`--recover --no-requeue`)**:
   ```powershell
   php artisan openmrs:provisioning-status --recover --no-requeue
   ```
   - Perintah ini meminta konfirmasi interaktif (`y/n`) lalu **hanya mengirim request `GET /ws/rest/v1/patient?identifier=<patient_identifier>`** ke OpenMRS (tidak pernah mengirim `POST`).
   - Jika pasien dengan identifier tersebut sudah ada di OpenMRS, baris otomatis ditautkan menjadi `linked` (`reconciled_linked`).
   - Jika pasien belum ada di OpenMRS (`0` hasil), status baris diubah dari `needs_reconciliation` menjadi **`failed`** dengan `last_error_code = reconciled_not_found` (`marked_failed`).
   - Mode `--recover --no-requeue` tetap diizinkan berjalan walaupun prasyarat provisioning belum lengkap (selama konfigurasi koneksi OpenMRS aktif valid), sedangkan **`--recover` tanpa `--no-requeue` (dengan re-queue otomatis) akan ditolak (`FAILURE`) apabila prasyarat provisioning seperti `OPENMRS_PATIENT_IDENTIFIER_LOCATION_UUID` belum lengkap**.
2. **Lengkapi konfigurasi & picu provisioning ulang**:
   - Setelah `OPENMRS_PATIENT_IDENTIFIER_LOCATION_UUID` diisi dengan UUID Location yang valid, jalankan `php artisan config:clear` dan pastikan `php artisan openmrs:provisioning-status` menampilkan `readiness: READY`.
   - Karena baris sudah berstatus `failed` (`reconciled_not_found`), saat pengguna memperbarui profil (`PUT/PATCH /api/profile` dengan `openmrs_consent: true`), `PatientProvisioningService::evaluateAndSchedule()` akan mengembalikan status ke `pending` (dengan mempertahankan `patient_identifier` yang sama) dan men-dispatch `ProvisionOpenMrsPatientJob` ke antrean `openmrs-provisioning`.
   - Sebagai alternatif dalam satu langkah apabila `readiness: READY` sudah terpenuhi, operator juga dapat menjalankan `php artisan openmrs:provisioning-status --recover` (tanpa `--no-requeue`) yang akan memverifikasi via `GET` lalu langsung mengantrekan ulang baris yang belum terbentuk di OpenMRS ke status `pending` (`requeued_pending`).

### 16.2 Perilaku `--recover --no-requeue` pada `openmrs_patient_links` vs `clinical_record_syncs`
- Untuk `openmrs_patient_links` (`app/Console/Commands/OpenMrsProvisioningStatus.php:138-141`), mode `--recover --no-requeue` **hanya mengirim `GET`** (`PatientProvisioningService::reconcileAndRecoverLink()`).
- Untuk `clinical_record_syncs` (`app/Console/Commands/OpenMrsProvisioningStatus.php:143-146`), ketika baris memiliki operasi void tertunda (`payload._reconciliation` dengan `remote_void_confirmed = false`), `OpenMrsVitalSignsService::reconcileClinicalRecordSync()` (`app/Services/OpenMrsVitalSignsService.php:887-930`) terlebih dahulu memeriksa status Encounter via `GET` (`tryCheckEncounterVoidStatus()`, baris `918`), lalu apabila Encounter masih aktif (`active`) akan **mengirim `DELETE` soft-void** (`voidEncounter()`, baris `925` → `DELETE /ws/rest/v1/encounter/{uuid}?reason=...` tanpa `purge=true`, baris `545-576`). Opsi `--no-requeue` pada alur ini hanya mencegah re-dispatch `SyncClinicalMeasurementsJob` untuk pembuatan/revisi Encounter baru (`app/Services/OpenMrsVitalSignsService.php:1026,1079`).
- **Peringatan operasional** *(berdasarkan pembacaan kode `OpenMrsProvisioningStatus.php:143-146` dan `OpenMrsVitalSignsService.php:887-930,545-576`; eksekusi live `Not yet verified`)*: **jangan** menjalankan `php artisan openmrs:provisioning-status --recover` (termasuk `--recover --no-requeue`) saat `OPENMRS_VITAL_SIGNS_SYNC_ENABLED=true` sebelum memeriksa baris `clinical_record_syncs` berstatus `needs_reconciliation`, karena untuk baris dengan void tertunda perintah tersebut dapat mengirim `DELETE` soft-void (tanpa `purge=true`) ke Encounter di server OpenMRS. Periksa lebih dulu secara *read-only*:
  - Jalankan `php artisan openmrs:provisioning-status` **tanpa `--recover`** (`app/Console/Commands/OpenMrsProvisioningStatus.php:38-49,350-378`) untuk melihat ringkasan `[Clinical Record Sync Summary]` (jumlah `needs_reconciliation` dan catatan void tertunda `vital_signs_not_enabled`).
  - Atau jalankan query baca saja pada tabel lokal: `SELECT id, health_record_id, sync_status, last_error_code FROM clinical_record_syncs WHERE sync_status = 'needs_reconciliation';`.

### 16.3 Fallback `OPENMRS_VITALS_LOCATION_UUID`
- `OPENMRS_VITALS_LOCATION_UUID` **boleh dibiarkan kosong** apabila memanfaatkan fallback otomatis ke `OPENMRS_PATIENT_IDENTIFIER_LOCATION_UUID` sebagaimana didefinisikan di `config/services.php:70`.
- `OpenMrsVitalSignsService::validatePrerequisitesForPayload()` (`app/Services/OpenMrsVitalSignsService.php:203-207`) memvalidasi bahwa nilai lokasi akhir (langsung maupun hasil fallback) berupa UUID valid.

### 16.4 Temuan Lapangan & Batasan yang Diketahui
- **Pengukuran pada akun ber-role `ADMIN`**:
  - *Pengamatan* (*Verified by local execution*): baris `clinical_record_syncs` milik akun `ADMIN` teramati berada pada status `pending`, `attempt_count = 0`, `last_error_code = null`.
  - *Alasan (berdasarkan pembacaan kode)*: `OpenMrsVitalSignsService::scheduleSyncForHealthRecord()` (`app/Services/OpenMrsVitalSignsService.php:109-114`) tidak men-dispatch `SyncClinicalMeasurementsJob` ketika `patient_uuid` kosong.
  - *Perilaku `last_error_code = patient_not_linked`*: pencatatan `patient_not_linked` di `SyncClinicalMeasurementsJob` (`app/Jobs/SyncClinicalMeasurementsJob.php:89-99`) diketahui dari pembacaan kode dan tetap *Not yet verified* pada eksekusi live.
- **Endpoint `/ws/rest/v1/diagnosis` dan `/ws/rest/v1` pada server uji**: kedua endpoint tersebut mengembalikan **HTTP 500** di server OpenMRS uji (*Verified against OpenMRS server*); penyebab pastinya belum diketahui (*Not yet verified*).
- **Link pasien remote yang ter-void**: salah satu akun uji teramati memiliki baris `openmrs_patient_links` berstatus `linked` yang menunjuk pasien lama yang sudah ter-void di OpenMRS. Kode saat ini belum memverifikasi status remote (`voided`) untuk baris yang sudah `linked`; opsi `--verify-linked` baru sebatas usulan dan **belum diterapkan**.
- **Encounter uji dari skrip**: Encounter uji yang dibuat oleh skrip pengujian manual di server OpenMRS belum di-void (*Not yet verified* status pembersihannya).

---

## 17. Cara Menjalankan Automated Test

```powershell
# Jalankan test integrasi hybrid OpenMRS (BMI, BP, Encounter/Obs, Profile Sync, Calorie History, Unified Medical History)
php artisan test tests/Feature/OpenMrsHybridIntegrationTest.php --compact

# Jalankan test patient provisioning, consent, dan generator Luhn Mod-30
php artisan test --compact tests/Feature/OpenMrsPatientProvisioningTest.php tests/Unit/OpenMrsPatientServiceLuhnMod30Test.php

# Jalankan seluruh test suite
php artisan test --compact
```

---

## 18. Matriks Verifikasi & Status Fitur

| Komponen / Alur | Status Implementasi Kode | Status Verifikasi Automated Test (`Http::fake`) | Status Verifikasi Live Server OpenMRS | Keterangan & Bukti Verifikasi |
|---|---|---|---|---|
| Registrasi, Login, Profil & Explicit Consent (`openmrs_consent`) | **Selesai** | *Verified by automated test* | *Verified by local execution* | Inisialisasi `openmrs_patient_links` (`awaiting_profile` -> `awaiting_consent` -> `pending`) tanpa memblokir autentikasi. |
| Generator Check Digit Identifier (`luhn_mod30`, himpunan base-30 IdGen) | **Selesai** | *Verified by automated test* | *Verified against OpenMRS server* | `10001 -> V`, `MR000001 -> N`, `MR000002 -> L`; identifier diterima oleh validator `LuhnMod30IdentifierValidator` pada tipe `"OpenMRS ID"`. |
| Kewajiban `identifiers[0].location` pada `POST /ws/rest/v1/patient` | **Selesai** | *Verified by automated test* | *Verified against OpenMRS server* | Uji manual 3 varian payload: tanpa `location` (HTTP 500, 0 pasien), dengan `names[0].preferred` tanpa `location` (HTTP 500, 0 pasien), dengan `location` valid (HTTP 201 Created). `OPENMRS_PATIENT_IDENTIFIER_LOCATION_UUID` wajib diisi UUID valid. |
| Pemecahan Nama Satu Kata (`familyName: "-"`) | **Selesai** | *Verified by automated test* | *Verified against OpenMRS server* | Nama satu kata dikirim dengan `familyName: "-"` dan diterima oleh OpenMRS 2.4.2 (tampil sebagai `"<Nama> -"` di UI OpenMRS). |
| Automatic Patient Provisioning End-to-End (`ProvisionOpenMrsPatientJob`) | **Selesai** | *Verified by automated test* | *Verified against OpenMRS server* | End-to-end terbukti: pre-flight `GET` berdasarkan identifier, `POST /ws/rest/v1/patient` dengan `location`, pasien terbentuk dan terlihat di server OpenMRS, status lokal menjadi `linked`. |
| Sinkronisasi Perubahan Demografis (`SyncOpenMrsPatientDemographicsJob`) | **Selesai** | *Verified by automated test* | *Not yet verified* | Flag `OPENMRS_PATIENT_SYNC_DEMOGRAPHICS=false` saat ini; update `POST /ws/rest/v1/person/{person_uuid}` belum diuji live ke server OpenMRS. |
| Sinkronisasi Tanda Vital BMI & Tekanan Darah (`SyncClinicalMeasurementsJob`) | **Selesai** | *Verified by automated test* | Sebagian: POST 201, GET Encounter 4 obs, dan job synced terbukti; void live dan idempotensi live Not yet verified | Metadata vital & `POST /encounter` Varian A (HTTP 201, 4 obs) serta `GET /encounter/<uuid>` (`voided=false`, 4 obs sesuai input) *Verified against OpenMRS server*; outbox Laravel (`synced`, `attempt_count=1`, `jobs` kosong) & `PATCH` lokal (lama `voided`, revisi `synced` — pengamatan pengguna) *Verified by local execution*; status voided di server, idempotensi live, dan pola BMI-only/BP-only live *Not yet verified*. |
| Soft-Void Encounter pada Update/Delete Pengukuran (`voidEncounter`) | **Selesai** | *Verified by automated test* | *Not yet verified* | Pada `PATCH` saat flag menyala, pengguna mengamati baris lokal lama `voided` dan revisi `synced` (*Verified by local execution*, pengamatan pengguna); konfirmasi status `voided` Encounter lama di server OpenMRS masih *Not yet verified*. |
| Perhitungan BMI, Skrining Tensi, Estimasi Kalori Makanan, & Riwayat Mandiri (`self_reported`) | **Selesai** | *Verified by automated test* | N/A (Lokal PostgreSQL Laravel) | Berjalan penuh di database PostgreSQL Laravel. |
