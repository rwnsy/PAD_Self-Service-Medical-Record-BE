<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tambahkan kolom `person_uuid` pada `openmrs_patient_links` secara idempotent
     * agar environment yang sudah menjalankan migrasi sebelumnya tetap kompatibel
     * tanpa perlu me-reset database.
     */
    public function up(): void
    {
        if (Schema::hasTable('openmrs_patient_links') && ! Schema::hasColumn('openmrs_patient_links', 'person_uuid')) {
            Schema::table('openmrs_patient_links', function (Blueprint $table) {
                $table->uuid('person_uuid')->nullable()->after('patient_uuid');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('openmrs_patient_links') && Schema::hasColumn('openmrs_patient_links', 'person_uuid')) {
            Schema::table('openmrs_patient_links', function (Blueprint $table) {
                $table->dropColumn('person_uuid');
            });
        }
    }
};
