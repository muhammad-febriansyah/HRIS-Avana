<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Office WiFi as a second way to prove an employee is at work.
 *
 * Each work location lists the networks that count as "in the office" — by
 * router BSSID (read by the Android app) and/or the office's public IP (seen
 * by the server for every client). The tenant policy decides how WiFi and the
 * GPS radius combine, and every punch records the IP it came from so HR can
 * be offered the office IP from real clock-ins.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_location_wifis', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('work_location_id')->constrained()->cascadeOnDelete();
            $table->string('ssid', 64);
            $table->string('bssid', 17)->nullable();
            $table->string('public_ip', 45)->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamps();

            $table->index(['tenant_id', 'work_location_id']);
        });

        Schema::table('attendance_policies', function (Blueprint $table) {
            $table->string('location_mode', 20)->default('radius')->after('attendance_scope');
        });

        Schema::table('attendances', function (Blueprint $table) {
            $table->string('location_verified_by', 20)->nullable()->after('location_status');
            $table->string('clock_in_ip', 45)->nullable()->after('clock_in_lng');
            $table->string('clock_in_wifi_ssid', 64)->nullable()->after('clock_in_ip');
            $table->string('clock_in_wifi_bssid', 17)->nullable()->after('clock_in_wifi_ssid');
            $table->string('clock_out_ip', 45)->nullable()->after('clock_out_lng');

            $table->index(['work_location_id', 'clock_in_ip']);
        });
    }

    public function down(): void
    {
        Schema::table('attendances', function (Blueprint $table) {
            $table->dropIndex(['work_location_id', 'clock_in_ip']);
            $table->dropColumn([
                'location_verified_by',
                'clock_in_ip',
                'clock_in_wifi_ssid',
                'clock_in_wifi_bssid',
                'clock_out_ip',
            ]);
        });

        Schema::table('attendance_policies', function (Blueprint $table) {
            $table->dropColumn('location_mode');
        });

        Schema::dropIfExists('work_location_wifis');
    }
};
