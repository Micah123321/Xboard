<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_traffic_report', function (Blueprint $table): void {
            // NULL distinguishes historical receipts from a genuine zero-byte report.
            $table->unsignedBigInteger('raw_upload')->nullable();
            $table->unsignedBigInteger('raw_download')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('v2_traffic_report', function (Blueprint $table): void {
            $table->dropColumn(['raw_upload', 'raw_download']);
        });
    }
};
