<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tabel outbox sinkronisasi data klinis ke OpenMRS (`clinical_record_syncs`),
     * tabel riwayat estimasi kalori makanan (`calorie_estimations`), dan kolom
     * tambahan opsional untuk riwayat kesehatan self-reported (`personal_medical_records`).
     */
    public function up(): void
    {
        Schema::create('clinical_record_syncs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users', 'user_id')->cascadeOnDelete();
            $table->foreignId('health_record_id')->nullable()->constrained('health_records', 'health_record_id')->nullOnDelete();
            $table->uuid('patient_uuid')->nullable()->index();
            $table->string('record_type', 32);
            $table->jsonb('payload')->nullable();
            $table->string('idempotency_key', 100)->unique();
            $table->uuid('encounter_uuid')->nullable()->index();
            $table->jsonb('observation_uuids')->nullable();
            $table->string('sync_status', 32)->index();
            $table->unsignedInteger('attempt_count')->default(0);
            $table->timestampTz('last_attempt_at')->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->timestampTz('synced_at')->nullable();
            $table->timestampsTz();

            $table->index(['user_id', 'sync_status']);
            $table->index('health_record_id');
        });

        Schema::create('calorie_estimations', function (Blueprint $table) {
            $table->id('calorie_estimation_id');
            $table->foreignId('user_id')->constrained('users', 'user_id')->cascadeOnDelete();
            $table->string('food_name', 255);
            $table->unsignedInteger('estimated_calories');
            $table->unsignedInteger('total_calories_min');
            $table->unsignedInteger('total_calories_max');
            $table->string('image_path', 500)->nullable();
            $table->jsonb('foods')->nullable();
            $table->text('notes')->nullable();
            $table->string('source', 32)->default('dummy');
            $table->boolean('is_mock')->default(true);
            $table->timestampTz('recorded_at');
            $table->timestampsTz();

            $table->index(['user_id', 'recorded_at']);
        });

        if (! Schema::hasColumns('personal_medical_records', ['record_type', 'reported_condition', 'notes'])) {
            Schema::table('personal_medical_records', function (Blueprint $table) {
                $table->string('record_type', 32)->default('visit_note');
                $table->string('reported_condition', 255)->nullable();
                $table->text('notes')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumns('personal_medical_records', ['record_type', 'reported_condition', 'notes'])) {
            Schema::table('personal_medical_records', function (Blueprint $table) {
                $table->dropColumn(['record_type', 'reported_condition', 'notes']);
            });
        }

        Schema::dropIfExists('calorie_estimations');
        Schema::dropIfExists('clinical_record_syncs');
    }
};
