<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasIndex('releases', 'releases_product_version_platform_arch_variant_unique')) {
            Schema::table('releases', function (Blueprint $table) {
                $table->dropUnique('releases_product_version_platform_arch_variant_unique');
            });
        }
        if (! Schema::hasIndex('releases', 'releases_product_ver_plat_arch_var_kind_unique')) {
            Schema::table('releases', function (Blueprint $table) {
                $table->unique(
                    ['product', 'version', 'platform', 'arch', 'variant', 'kind'],
                    'releases_product_ver_plat_arch_var_kind_unique'
                );
            });
        }
    }

    public function down(): void
    {
        Schema::table('releases', function (Blueprint $table) {
            $table->dropUnique('releases_product_ver_plat_arch_var_kind_unique');
            $table->unique(
                ['product', 'version', 'platform', 'arch', 'variant'],
                'releases_product_version_platform_arch_variant_unique'
            );
        });
    }
};
