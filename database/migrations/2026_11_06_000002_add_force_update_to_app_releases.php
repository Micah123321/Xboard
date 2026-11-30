<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('app_releases', 'force_update')) {
            Schema::table('app_releases', function (Blueprint $table): void {
                $table->boolean('force_update')->default(false)->after('min_supported_version_code');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('app_releases', 'force_update')) {
            Schema::table('app_releases', function (Blueprint $table): void {
                $table->dropColumn('force_update');
            });
        }
    }
};
