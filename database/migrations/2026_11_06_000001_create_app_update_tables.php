<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('app_release_state', function (Blueprint $t): void {
            $t->unsignedInteger('id')->primary();
            $t->unsignedBigInteger('sequence')->default(0);
            $t->unsignedBigInteger('revision')->default(1);
        });
        DB::table('app_release_state')->insert(['id' => 1, 'sequence' => 0, 'revision' => 1]);
        Schema::create('app_releases', function (Blueprint $t): void {
            $t->char('id', 36)->primary();
            $t->string('package_name', 200);
            $t->string('version_name', 100);
            $t->unsignedInteger('version_code')->unique();
            $t->string('channel', 16)->index();
            $t->string('status', 16)->default('draft')->index();
            $t->text('notes');
            $t->unsignedInteger('min_supported_version_code')->default(0);
            $t->unsignedBigInteger('mandatory_after')->default(0);
            $t->unsignedSmallInteger('rollout_percent')->default(100);
            $t->unsignedBigInteger('published_at')->nullable();
            $t->unsignedBigInteger('revision')->default(1);
            $t->string('verification_error', 100)->nullable();
            $t->unsignedBigInteger('created_at');
            $t->unsignedBigInteger('updated_at');
        });
        Schema::create('app_release_artifacts', function (Blueprint $t): void {
            $t->char('id', 36)->primary();
            $t->char('release_id', 36);
            $t->foreign('release_id')->references('id')->on('app_releases')->restrictOnDelete();
            $t->string('abi', 20);
            $t->string('url', 2048);
            $t->char('sha256', 64);
            $t->unsignedBigInteger('size');
            $t->unsignedInteger('min_sdk');
            $t->unsignedInteger('target_sdk');
            $t->char('signer_sha256', 64);
            $t->string('storage_path', 80);
            $t->string('status', 16)->default('verified');
            $t->unsignedBigInteger('revision')->default(1);
            $t->unsignedBigInteger('verified_at');
            $t->unsignedBigInteger('created_at');
            $t->unsignedBigInteger('updated_at');
            $t->unique(['release_id', 'abi'], 'app_artifact_release_abi_unique');
        });
        Schema::create('app_release_manifests', function (Blueprint $t): void {
            $t->string('channel', 16)->primary();
            $t->unsignedBigInteger('sequence');
            $t->unsignedBigInteger('revision');
            $t->longText('envelope_json');
            $t->unsignedBigInteger('expires_at');
            $t->unsignedBigInteger('created_at');
            $t->unsignedBigInteger('updated_at');
        });
        Schema::create('app_release_events', function (Blueprint $t): void {
            $t->bigIncrements('id');
            $t->char('event_id', 36)->unique();
            $t->char('installation_hash', 64);
            $t->char('release_id', 36);
            $t->foreign('release_id')->references('id')->on('app_releases')->restrictOnDelete();
            $t->string('event', 24);
            $t->unsignedInteger('version_code');
            $t->string('error_code', 80)->nullable();
            $t->char('payload_hash', 64);
            $t->unsignedBigInteger('revision')->default(1);
            $t->unsignedBigInteger('created_at');
            $t->unsignedBigInteger('updated_at');
            $t->index(['release_id', 'event']);
        });
    }

    public function down(): void
    {
        foreach (['app_release_events', 'app_release_manifests', 'app_release_artifacts', 'app_releases', 'app_release_state'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
