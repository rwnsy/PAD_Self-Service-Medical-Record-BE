<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Mapping 1:1 antara akun Laravel dan Patient OpenMRS, beserta status provisioning.
     * Tidak menyimpan NIK atau PHI lain; hanya UUID Patient dan identifier internal aplikasi.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Persetujuan pemrosesan data ke OpenMRS. Belum ada endpoint yang mengisinya (lihat docs/openmrs-patient-integration.md).
            $table->timestampTz('openmrs_consent_at')->nullable();
        });

        Schema::create('openmrs_patient_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users', 'user_id')->cascadeOnDelete();
            $table->uuid('patient_uuid')->nullable()->unique();
            $table->string('patient_identifier', 50)->nullable()->unique();
            $table->string('status', 32)->index();
            $table->string('link_source', 32);
            $table->timestampTz('verified_at')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users', 'user_id')->nullOnDelete();
            $table->unsignedInteger('attempt_count')->default(0);
            $table->timestampTz('last_attempt_at')->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('openmrs_patient_links');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('openmrs_consent_at');
        });
    }
};
