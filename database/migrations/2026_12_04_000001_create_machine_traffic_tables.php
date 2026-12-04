<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_machine_traffic_state', function (Blueprint $table) {
            $table->unsignedBigInteger('machine_id')->primary();
            $table->foreign('machine_id')->references('id')->on('v2_server_machine')->cascadeOnDelete();
            $table->unsignedBigInteger('started_at');
            $table->unsignedBigInteger('sampled_at');
            $table->string('boot_id', 128);
            $table->json('interfaces');
            $table->unsignedBigInteger('rx')->default(0);
            $table->unsignedBigInteger('tx')->default(0);
            $table->boolean('measured')->default(false);
            $table->boolean('partial')->default(false);
        });
        Schema::create('v2_machine_traffic_day', function (Blueprint $table) {
            $table->unsignedBigInteger('machine_id');
            $table->foreign('machine_id')->references('id')->on('v2_server_machine')->cascadeOnDelete();
            $table->date('day');
            $table->primary(['machine_id', 'day']);
            $table->unsignedBigInteger('rx');
            $table->unsignedBigInteger('tx');
            $table->boolean('measured');
            $table->boolean('partial');
            $table->boolean('estimated_day');
            $table->boolean('estimated_month');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_machine_traffic_day');
        Schema::dropIfExists('v2_machine_traffic_state');
    }
};
