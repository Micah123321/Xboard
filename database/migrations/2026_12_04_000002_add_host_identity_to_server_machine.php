<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_server_machine', function (Blueprint $table) {
            $table->string('host_id', 64)->nullable()->unique();
        });
        Schema::table('v2_server', function (Blueprint $table) {
            $table->foreignId('host_machine_id')->nullable()->constrained('v2_server_machine')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('v2_server', function (Blueprint $table) {
            $table->dropConstrainedForeignId('host_machine_id');
        });
        Schema::table('v2_server_machine', function (Blueprint $table) {
            $table->dropUnique(['host_id']);
            $table->dropColumn('host_id');
        });
    }
};
