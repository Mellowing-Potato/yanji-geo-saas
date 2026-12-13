<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('instance_settings')) {
            Schema::table('instance_settings', function (Blueprint $table) {
                if (! Schema::hasColumn('instance_settings', 'brand_name')) {
                    $table->string('brand_name', 40)->nullable();
                }
                if (! Schema::hasColumn('instance_settings', 'brand_logo_path')) {
                    $table->string('brand_logo_path', 255)->nullable();
                }
                if (! Schema::hasColumn('instance_settings', 'brand_logo_mime')) {
                    $table->string('brand_logo_mime', 40)->nullable();
                }
                if (! Schema::hasColumn('instance_settings', 'brand_logo_version')) {
                    $table->string('brand_logo_version', 40)->nullable();
                }
            });
        }

        if (Schema::hasTable('tenants')) {
            Schema::table('tenants', function (Blueprint $table) {
                if (! Schema::hasColumn('tenants', 'brand_name')) {
                    $table->string('brand_name', 40)->nullable();
                }
                if (! Schema::hasColumn('tenants', 'brand_logo_path')) {
                    $table->string('brand_logo_path', 255)->nullable();
                }
                if (! Schema::hasColumn('tenants', 'brand_logo_mime')) {
                    $table->string('brand_logo_mime', 40)->nullable();
                }
                if (! Schema::hasColumn('tenants', 'brand_logo_version')) {
                    $table->string('brand_logo_version', 40)->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('instance_settings')) {
            Schema::table('instance_settings', function (Blueprint $table) {
                $columns = array_values(array_filter(
                    ['brand_name', 'brand_logo_path', 'brand_logo_mime', 'brand_logo_version'],
                    static fn (string $column): bool => Schema::hasColumn('instance_settings', $column),
                ));
                if ($columns !== []) {
                    $table->dropColumn($columns);
                }
            });
        }

        if (Schema::hasTable('tenants')) {
            Schema::table('tenants', function (Blueprint $table) {
                $columns = array_values(array_filter(
                    ['brand_name', 'brand_logo_path', 'brand_logo_mime', 'brand_logo_version'],
                    static fn (string $column): bool => Schema::hasColumn('tenants', $column),
                ));
                if ($columns !== []) {
                    $table->dropColumn($columns);
                }
            });
        }
    }
};
