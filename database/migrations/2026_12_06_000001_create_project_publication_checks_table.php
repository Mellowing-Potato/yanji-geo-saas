<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GEO-08：发布后可抓取与事实漂移复核不可变历史快照表。
 *
 * 契约：
 *  - 严格受 tenant_id + project_id 双重隔离；
 *  - 仅记录已确认公开的发布链接（草稿 URL 绝不入库）；
 *  - 快照一经写入禁止原地覆写，每次复核新增一行并与 previous_check_id 串联对比。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_publication_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->unsignedBigInteger('created_by')->nullable();

            $table->string('source_type', 32); // article_publication | manual_publication | remediation_brief
            $table->unsignedBigInteger('source_id');
            $table->unsignedBigInteger('article_id')->nullable();
            $table->unsignedInteger('article_version')->nullable();

            $table->string('requested_url', 2000);
            $table->string('final_url', 2000)->nullable();
            $table->json('redirect_chain')->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('check_status', 32); // ok | drift_detected | missing_or_error | unverifiable_blocked
            $table->string('status_reason', 64)->nullable();

            $table->boolean('has_noindex')->default(false);
            $table->json('noindex_signals')->nullable();
            $table->string('canonical_url', 2000)->nullable();
            $table->string('canonical_status', 32)->default('unknown'); // self | cross_page | missing | invalid | not_applicable | unknown

            $table->string('page_title', 500)->nullable();
            $table->string('h1_text', 500)->nullable();
            $table->string('content_fingerprint', 64)->nullable();
            $table->text('content_excerpt')->nullable();
            $table->unsignedInteger('word_count')->default(0);

            $table->unsignedBigInteger('previous_check_id')->nullable();
            $table->json('diff_summary')->nullable();
            $table->json('fact_drift_findings')->nullable();

            $table->timestamp('checked_at');
            $table->timestamps();

            $table->index(['tenant_id', 'project_id', 'checked_at'], 'ppc_tenant_project_checked');
            $table->index(['tenant_id', 'project_id', 'source_type', 'source_id'], 'ppc_tenant_project_source');
            $table->index(['tenant_id', 'project_id', 'check_status'], 'ppc_tenant_project_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_publication_checks');
    }
};
