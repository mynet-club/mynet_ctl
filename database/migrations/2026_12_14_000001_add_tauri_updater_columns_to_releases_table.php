<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('releases', function (Blueprint $table) {
            if (! Schema::hasColumn('releases', 'tauri_updater_filename')) {
                $table->string('tauri_updater_filename', 255)->nullable()->after('signature')
                    ->comment('Tauri v2 updater 独立更新归档文件名（与普通安装包解耦）');
            }
            if (! Schema::hasColumn('releases', 'tauri_updater_file_path')) {
                $table->string('tauri_updater_file_path', 512)->nullable()->after('tauri_updater_filename')
                    ->comment('Tauri v2 updater 独立更新归档存储路径');
            }
            if (! Schema::hasColumn('releases', 'tauri_updater_sha256')) {
                $table->string('tauri_updater_sha256', 64)->nullable()->after('tauri_updater_file_path')
                    ->comment('Tauri v2 updater 独立更新归档 SHA256');
            }
            if (! Schema::hasColumn('releases', 'tauri_updater_signature')) {
                $table->text('tauri_updater_signature')->nullable()->after('tauri_updater_sha256')
                    ->comment('Tauri signer 生成的独立 minisign 签名（严禁写入 MyNet v1 签名）');
            }
        });
    }

    public function down(): void
    {
        Schema::table('releases', function (Blueprint $table) {
            foreach ([
                'tauri_updater_signature',
                'tauri_updater_sha256',
                'tauri_updater_file_path',
                'tauri_updater_filename',
            ] as $col) {
                if (Schema::hasColumn('releases', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
