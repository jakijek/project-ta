<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('devices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('mqtt_key')->unique();
            $table->string('hardware_id')->nullable()->unique();
            $table->string('name');
            $table->string('token_hash');
            $table->string('firmware_version')->nullable();
            $table->timestampTz('last_seen_at')->nullable()->index();
            $table->timestamps();
        });
        Schema::create('device_latest_states', function (Blueprint $table) {
            $table->foreignUuid('device_id')->primary()->constrained()->cascadeOnDelete();
            $table->decimal('temperature_c', 5, 2)->nullable();
            $table->decimal('humidity_pct', 5, 2)->nullable();
            $table->unsignedInteger('gas_adc')->nullable();
            $table->smallInteger('rssi_dbm')->nullable();
            $table->unsignedBigInteger('uptime_s')->nullable();
            $table->string('boot_id')->nullable();
            $table->unsignedBigInteger('sequence')->nullable();
            $table->timestampTz('received_at');
            $table->json('raw_payload');
        });
        Schema::create('sensor_readings', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('device_id')->constrained()->cascadeOnDelete();
            $table->decimal('temperature_c', 5, 2)->nullable();
            $table->decimal('humidity_pct', 5, 2)->nullable();
            $table->unsignedInteger('gas_adc')->nullable();
            $table->smallInteger('rssi_dbm')->nullable();
            $table->timestampTz('recorded_at');
            $table->unique(['device_id', 'recorded_at']);
        });
        Schema::create('device_settings', function (Blueprint $table) {
            $table->foreignUuid('device_id')->primary()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('gas_trigger_threshold')->default(550);
            $table->unsignedInteger('gas_reset_threshold')->default(500);
            $table->unsignedSmallInteger('trigger_duration_sec')->default(10);
            $table->unsignedInteger('capture_cooldown_sec')->default(600);
            $table->unsignedSmallInteger('telemetry_interval_sec')->default(5);
            $table->string('camera_resolution')->default('VGA');
            $table->unsignedSmallInteger('jpeg_quality')->default(12);
            $table->unsignedInteger('desired_version')->default(1);
            $table->unsignedInteger('applied_version')->nullable();
            $table->string('sync_status')->default('pending');
            $table->timestamps();
        });
        Schema::create('capture_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('device_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('source');
            $table->string('status')->index();
            $table->timestampTz('requested_at');
            $table->timestampTz('expires_at')->index();
            $table->timestampTz('acknowledged_at')->nullable();
            $table->timestampTz('uploaded_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamps();
        });
        Schema::create('detections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('device_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('capture_request_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('source');
            $table->string('status')->index();
            $table->string('original_path');
            $table->string('annotated_path')->nullable();
            $table->string('dominant_class')->nullable()->index();
            $table->decimal('dominant_confidence', 8, 6)->nullable();
            $table->unsignedInteger('object_count')->default(0);
            $table->string('model_name')->nullable();
            $table->string('model_version')->nullable();
            $table->decimal('inference_ms', 10, 2)->nullable();
            $table->json('sensor_snapshot')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamps();
        });
        Schema::create('detection_objects', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('detection_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('class_id');
            $table->string('class_name');
            $table->decimal('confidence', 8, 6);
            $table->decimal('x1', 10, 3);
            $table->decimal('y1', 10, 3);
            $table->decimal('x2', 10, 3);
            $table->decimal('y2', 10, 3);
            $table->timestamps();
        });
        Schema::create('device_events', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('device_id')->constrained()->cascadeOnDelete();
            $table->string('event_id')->nullable();
            $table->string('event_type')->index();
            $table->string('severity');
            $table->json('payload');
            $table->timestampTz('occurred_at');
            $table->timestampTz('received_at');
            $table->unique(['device_id', 'event_id']);
        });
        Schema::create('notification_logs', function (Blueprint $table) {
            $table->id();
            $table->string('event_type');
            $table->string('reference_type');
            $table->string('reference_id');
            $table->string('channel');
            $table->string('dedup_key')->unique();
            $table->string('status')->index();
            $table->timestampTz('sent_at')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamps();
        });
        Schema::create('app_settings', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->json('value');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['app_settings', 'notification_logs', 'device_events', 'detection_objects', 'detections', 'capture_requests', 'device_settings', 'sensor_readings', 'device_latest_states', 'devices'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
