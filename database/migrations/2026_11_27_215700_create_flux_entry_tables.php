<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_flux_entry_groups', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('name', 100);
            $table->unsignedBigInteger('tunnel_id');
            $table->char('source_key', 64);
            $table->unsignedBigInteger('revision')->default(1);
            $table->boolean('active')->default(true);
            $table->unsignedBigInteger('created_at');
        });
        Schema::create('v2_flux_entry_bindings', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('group_id')->index();
            $table->unsignedBigInteger('server_id')->unique();
            $table->unsignedBigInteger('forward_id');
            $table->unique(['group_id', 'forward_id']);
        });
        Schema::create('v2_flux_entry_batches', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('group_id')->index();
            $table->unsignedBigInteger('revision');
            $table->json('snapshot');
            $table->unsignedBigInteger('created_at');
            $table->boolean('rolled_back')->default(false);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_flux_entry_batches');
        Schema::dropIfExists('v2_flux_entry_bindings');
        Schema::dropIfExists('v2_flux_entry_groups');
    }
};
