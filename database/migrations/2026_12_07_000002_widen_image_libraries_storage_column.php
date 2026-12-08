<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 扩展 image_libraries.storage 字段长度至 255，容纳本地隔离路径
 * local:generated-images/tenant-{id}/{uuid}.{ext}（PostgreSQL 严格校验 varchar(60)）。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            // SQLite 不限制 varchar 长度，跳过表重建以避免触碰 article_images 外键。
            return;
        }

        Schema::table('image_libraries', function (Blueprint $table) {
            $table->string('storage', 255)->nullable()->change();
        });
    }

    public function down(): void
    {
        // Widen-only migration: existing local generated-image paths (>60 chars) must not be truncated on rollback.
    }
};
