<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('v2_ai_credit_account_claims')) {
            Schema::create('v2_ai_credit_account_claims', function (Blueprint $table) {
                $table->unsignedBigInteger('user_id')->primary();
                $table->unsignedBigInteger('first_grant_id')->nullable()->index();
                $table->unsignedInteger('claimed_at');
                $table->unsignedInteger('created_at');
                $table->unsignedInteger('updated_at');
            });
        }

        // Never change the amount of a request that may already exist upstream.
        DB::table('v2_ai_credit_grants')->whereIn('status', ['eligible', 'failed'])
            ->where('attempts', 0)->whereNull('bridge_url')->whereNull('issued_at')
            ->whereNull('upstream_id')->whereNull('code')->where('amount_usd_cents', '>', 5000)
            ->update(['amount_usd_cents' => 5000, 'updated_at' => time()]);

        DB::table('v2_ai_credit_grants')->select('user_id')->distinct()
            ->orderBy('user_id')->chunkById(500, function ($users) {
                foreach ($users as $row) {
                    DB::transaction(function () use ($row) {
                        DB::table('v2_user')->where('id', $row->user_id)->lockForUpdate()->first();
                        $first = DB::table('v2_ai_credit_grants')->where('user_id', $row->user_id)
                            ->where(function ($query) {
                                $query->whereNotNull('issued_at')->orWhereNotNull('upstream_id')->orWhereNotNull('code')
                                    ->orWhere('attempts', '>', 0)->orWhereNotNull('bridge_url')
                                    ->orWhereIn('status', ['issued', 'redeemed', 'generating', 'reconciling']);
                            })
                            ->orderByRaw("CASE WHEN issued_at IS NOT NULL OR status IN ('issued', 'redeemed') THEN 0 ELSE 1 END")
                            ->orderBy('id')->first(['id', 'created_at', 'issued_at']);
                        if (!$first) return;
                        $now = time();
                        DB::table('v2_ai_credit_account_claims')->insertOrIgnore([
                            'user_id' => $row->user_id, 'first_grant_id' => $first->id,
                            'claimed_at' => $first->issued_at ?? $first->created_at ?? $now,
                            'created_at' => $now, 'updated_at' => $now,
                        ]);
                        DB::table('v2_ai_credit_grants')->where('user_id', $row->user_id)
                            ->where('id', '!=', $first->id)->whereIn('status', ['eligible', 'failed'])
                            ->where('attempts', 0)->whereNull('bridge_url')->whereNull('issued_at')
                            ->whereNull('upstream_id')->whereNull('code')
                            ->update(['status' => 'revoked', 'last_error' => '账号已占用一次领取机会，其他未领取资格已关闭', 'updated_at' => $now]);
                    });
                }
            }, 'user_id');
    }

    public function down(): void
    {
        // Reverting schema does not resurrect retired grants or increase capped amounts.
        Schema::dropIfExists('v2_ai_credit_account_claims');
    }
};
