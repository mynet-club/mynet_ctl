<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('releases', function (Blueprint $table) {
            if (! Schema::hasColumn('releases', 'signature')) {
                $table->string('signature', 255)->nullable()->after('sha256')
                    ->comment('Ed25519 产物签名: v1:<key_id>:<base64>');
            }
            if (! Schema::hasColumn('releases', 'channel')) {
                $table->string('channel', 16)->default('stable')->after('is_stable')
                    ->comment('发布渠道: dev | beta | stable');
            }
            if (! Schema::hasColumn('releases', 'rollout_percent')) {
                $table->unsignedTinyInteger('rollout_percent')->default(100)->after('channel')
                    ->comment('灰度放量百分比 0-100');
            }
            if (! Schema::hasColumn('releases', 'min_version')) {
                $table->string('min_version', 64)->nullable()->after('rollout_percent')
                    ->comment('最低兼容版本 / 防降级基线');
            }
            if (! Schema::hasColumn('releases', 'paused')) {
                $table->boolean('paused')->default(false)->after('min_version')
                    ->comment('紧急熔断开关: true 时暂停自动静默升级');
            }
        });
    }

    public function down(): void
    {
        Schema::table('releases', function (Blueprint $table) {
            foreach (['paused', 'min_version', 'rollout_percent', 'channel', 'signature'] as $col) {
                if (Schema::hasColumn('releases', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
