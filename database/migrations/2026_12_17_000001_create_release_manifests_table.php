<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('release_manifests', function (Blueprint $table) {
            $table->id();
            $table->string('product', 64);
            $table->string('version', 64);
            $table->string('channel', 16)->default('stable');
            $table->boolean('is_stable')->default(true);
            $table->boolean('paused')->default(false);
            $table->string('manifest_sha256', 64);
            $table->text('signature');
            $table->string('tips_kb_version', 64);
            $table->string('tips_kb_sha256', 64);
            $table->string('file_path', 255);
            $table->string('sig_path', 255);
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->tinyInteger('status')->default(1);
            $table->timestamps();

            $table->unique(['product', 'version'], 'release_manifests_product_version_unique');
            $table->index(['product', 'channel', 'status'], 'release_manifests_product_channel_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('release_manifests');
    }
};
