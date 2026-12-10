<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GEO-06：支持将基建/代理/误配置导致 0 合格样本的失败测试批标记归档。
 *
 * 契约：
 * - 归档仅打标记（archived_at / archived_by / archive_reason），严禁物理删除运行或费用审计记录；
 * - 仅合格样本数为 0 且已结束的测试批允许归档，已有合格联网样本的真实监测批禁止归档；
 * - 归档批次保留于运行历史审计视图，但默认排除出客户周期战报分母与同口径概览。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_visibility_runs', function (Blueprint $table) {
            $table->timestamp('archived_at')->nullable();
            $table->unsignedBigInteger('archived_by')->nullable();
            $table->string('archive_reason', 255)->nullable();

            $table->index(['tenant_id', 'project_id', 'archived_at'], 'avr_tenant_proj_archived');
        });
    }

    public function down(): void
    {
        Schema::table('ai_visibility_runs', function (Blueprint $table) {
            $table->dropIndex('avr_tenant_proj_archived');
            $table->dropColumn([
                'archived_at',
                'archived_by',
                'archive_reason',
            ]);
        });
    }
};
