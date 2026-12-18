<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('package_index_locks', function (Blueprint $table) {
            $table->string('package', 64)->primary();
        });

        Schema::create('package_indexes', function (Blueprint $table) {
            $table->id();
            $table->string('package', 64);
            $table->string('channel', 16);
            $table->unsignedBigInteger('sequence');
            $table->string('key_id', 16);
            $table->timestamp('issued_at');
            $table->timestamp('expires_at');
            $table->char('index_sha256', 64);
            $table->text('signature');
            $table->string('file_path', 255);
            $table->string('sig_path', 255);
            $table->text('revocations_json');
            $table->unsignedInteger('candidate_count')->default(0);
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->tinyInteger('status')->default(1);
            $table->timestamps();

            $table->unique(['package', 'channel', 'sequence'], 'package_indexes_pkg_channel_seq_unique');
            $table->index(['package', 'channel', 'status', 'sequence'], 'package_indexes_pkg_channel_status_seq_idx');
        });

        Schema::create('package_candidates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('package_index_id')->constrained('package_indexes')->cascadeOnDelete();
            $table->string('package', 64);
            $table->string('index_channel', 16);
            $table->string('channel', 16);
            $table->unsignedBigInteger('sequence');
            $table->string('version', 64);
            $table->string('build_id', 128);
            $table->string('target_os', 32);
            $table->string('target_arch', 32);
            $table->string('target_libc', 32)->nullable();
            $table->string('target_sdk_series', 32)->nullable();
            $table->string('target_abi', 64)->nullable();
            $table->boolean('platform_independent')->default(false);
            $table->unsignedBigInteger('size');
            $table->unsignedBigInteger('unpacked_size');
            $table->string('url', 512);
            $table->char('sha256', 64);
            $table->string('signature_ref', 512);
            $table->char('manifest_sha256', 64);
            $table->text('provides_json');
            $table->text('requires_json');
            $table->text('install_json');
            $table->boolean('paused')->default(false);
            $table->boolean('revoked')->default(false);
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->unique(['package_index_id', 'build_id'], 'package_candidates_index_build_unique');
            $table->index(['package', 'index_channel', 'target_os', 'target_arch'], 'package_candidates_pkg_chan_target_idx');
            $table->index(['package', 'version', 'build_id'], 'package_candidates_pkg_ver_build_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('package_candidates');
        Schema::dropIfExists('package_indexes');
        Schema::dropIfExists('package_index_locks');
    }
};
