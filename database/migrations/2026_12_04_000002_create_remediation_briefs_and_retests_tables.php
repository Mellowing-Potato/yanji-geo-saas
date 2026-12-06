<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GEO-03：趋势纠偏 / 内容翻新行动简报与不可变复测对照快照表结构。
 *
 * 契约：
 * - 严格按 tenant_id + project_id 双层归属隔离；
 * - 简报仅承载待审行动计划与人工确认状态，绝不自动公开发布文章；
 * - 复测对照快照记录 (question_set_version_id, config_version) 同口径核对结果，
 *   引擎或问集变化时强制标 comparable=false 单独分段，绝不拼接为同一趋势。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_remediation_briefs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('source_type', 32);
            $table->string('insight_type', 48);
            $table->unsignedBigInteger('question_set_id')->nullable();
            $table->unsignedBigInteger('question_set_version_id')->nullable();
            $table->string('config_version', 120)->nullable();
            $table->string('question_item_key', 120)->nullable();
            $table->string('target_question', 1000);
            $table->string('baseline_batch_id', 120)->nullable();
            $table->string('current_batch_id', 120)->nullable();
            $table->string('engine_key', 64)->nullable();
            $table->unsignedBigInteger('fact_conflict_id')->nullable();
            $table->json('evidence_snapshot');
            $table->string('title', 200);
            $table->text('diagnosis_summary');
            $table->json('facts_to_add')->nullable();
            $table->json('materials_to_reference')->nullable();
            $table->text('target_sections')->nullable();
            $table->text('optimization_goals');
            $table->foreignId('target_article_id')->nullable()->constrained('articles')->nullOnDelete();
            $table->unsignedInteger('target_article_version_before')->nullable();
            $table->unsignedInteger('target_article_version_after')->nullable();
            $table->foreignId('refiner_execution_id')->nullable()->constrained('skill_executions')->nullOnDelete();
            $table->string('published_url', 2000)->nullable();
            $table->timestamp('content_published_at')->nullable();
            $table->string('status', 32)->default('draft');
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'project_id', 'status'], 'prb_tenant_proj_status');
            $table->index(
                ['tenant_id', 'project_id', 'question_set_version_id', 'config_version'],
                'prb_tenant_proj_cohort'
            );
        });

        Schema::create('project_remediation_retests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('brief_id')->constrained('project_remediation_briefs')->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('baseline_batch_id', 120)->nullable();
            $table->string('retest_batch_id', 120);
            $table->unsignedBigInteger('question_set_version_id')->nullable();
            $table->string('config_version', 120)->nullable();
            $table->string('engine_key', 64)->nullable();
            $table->boolean('comparable')->default(false);
            $table->string('comparability_note', 500)->nullable();
            $table->unsignedInteger('article_version_after')->nullable();
            $table->timestamp('content_published_at')->nullable();
            $table->json('before_snapshot');
            $table->json('after_snapshot');
            $table->json('delta_summary');
            $table->timestamp('recorded_at');
            $table->timestamps();

            $table->index(['tenant_id', 'project_id', 'brief_id', 'recorded_at'], 'prr_tenant_proj_brief_rec');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_remediation_retests');
        Schema::dropIfExists('project_remediation_briefs');
    }
};
