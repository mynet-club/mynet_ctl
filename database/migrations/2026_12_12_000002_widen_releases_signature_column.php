<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('releases', function (Blueprint $table) {
            if (Schema::hasColumn('releases', 'signature')) {
                $table->text('signature')->nullable()->change()
                    ->comment('Ed25519 (v1:<key_id>:<base64>) 或 Tauri minisign 签名');
            }
        });
    }

    public function down(): void
    {
        Schema::table('releases', function (Blueprint $table) {
            if (Schema::hasColumn('releases', 'signature')) {
                $table->string('signature', 255)->nullable()->change();
            }
        });
    }
};
