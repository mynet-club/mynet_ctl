<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bundle_manifests', function (Blueprint $table) {
            $table->id();
            $table->string('edition', 32);
            $table->string('release_version', 64);
            $table->string('channel', 16);
            $table->unsignedBigInteger('sequence');
            $table->string('key_id', 16);
            $table->timestamp('issued_at');
            $table->timestamp('expires_at');
            $table->string('target_key', 191);
            $table->string('target_os', 32);
            $table->string('target_arch', 32);
            $table->string('target_libc', 32)->nullable();
            $table->string('target_sdk_series', 32)->nullable();
            $table->string('target_abi', 64)->nullable();
            $table->char('manifest_sha256', 64);
            $table->text('signature');
            $table->string('file_path', 255);
            $table->string('sig_path', 255);
            $table->text('recommended_json');
            $table->text('optional_packages_json')->nullable();
            $table->text('installers_json');
            $table->text('revocations_json');
            $table->boolean('paused')->default(false);
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->tinyInteger('status')->default(1);
            $table->timestamps();

            $table->unique(['edition', 'channel', 'target_key', 'sequence'], 'bundle_manifests_ed_ch_tgt_seq_unique');
            $table->index(['edition', 'channel', 'target_key', 'release_version'], 'bundle_manifests_ed_ch_tgt_ver_idx');
            $table->index(['edition', 'channel', 'target_os', 'target_arch', 'status'], 'bundle_manifests_ed_ch_os_arch_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bundle_manifests');
    }
};
