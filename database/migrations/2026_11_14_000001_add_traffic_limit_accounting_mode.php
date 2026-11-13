<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('v2_server', 'traffic_limit_accounting_mode')) {
            Schema::table('v2_server', function (Blueprint $table): void {
                $table->string('traffic_limit_accounting_mode', 24)->default('proxy')
                    ->comment('Quota accounting: proxy bytes or estimated bidirectional forwarding bytes');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('v2_server', 'traffic_limit_accounting_mode')) {
            Schema::table('v2_server', function (Blueprint $table): void {
                $table->dropColumn('traffic_limit_accounting_mode');
            });
        }
    }
};
