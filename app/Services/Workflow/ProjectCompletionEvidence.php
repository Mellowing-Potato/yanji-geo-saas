<?php

namespace App\Services\Workflow;

use App\Models\AiVisibilityRun;
use App\Models\ArticlePublication;
use App\Models\ManualPublication;
use App\Models\Project;
use App\Models\PublishingChannel;
use App\Models\SkillExecution;
use App\Services\Enums\WorkflowStage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** 项目阶段与下一步建议共用的完成证据，不生成额外执行或计费记录。 */
final class ProjectCompletionEvidence
{
    /** @return list<string> 已完成的工作流能力，兼容旧技能执行与专用监测入口。 */
    public function completedSkillIds(Project $project): array
    {
        $completedSkillIds = SkillExecution::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->where('status', 'completed')
            ->whereNotIn('skill_id', ['yao-geo-effect-monitor', 'yao-geo-channel-publishing'])
            ->distinct()
            ->pluck('skill_id')
            ->all();

        // 阶段一（研究拓词）：固定问集或已入库知识材料 + 核准品牌事实卡即代表真实研究底座已完成，
        // 无需强迫用户重复运行意图挖掘技能，也不伪造任何执行或计费记录。
        if ($this->hasResearchEvidence($project)) {
            $completedSkillIds[] = WorkflowStage::Research->skillIds()[0];
        }

        // 阶段二（策略诊断）：官网技术体检、事实幻觉核查或周期诊断战报属于真实策略诊断交付物，
        // 单纯的裸监测运行不在此列（仍保持发布前基线不越级完成策略阶段的边界）。
        if ($this->hasStrategyEvidence($project)) {
            $completedSkillIds[] = WorkflowStage::Strategy->skillIds()[0];
        }

        // 专用业务入口以实际发布证据完成，不生成模型执行或计费记录。
        if ($this->firstPublishedAt($project) !== null) {
            $completedSkillIds[] = 'yao-geo-channel-publishing';
        }

        // 发布前的监测是基线，不是发布后的效果监测。assist 行只负责记账。
        if ($this->hasPostPublicationMonitoring($project)) {
            $completedSkillIds[] = WorkflowStage::Monitoring->skillIds()[0];
        }

        return array_values(array_unique($completedSkillIds));
    }

    /** 本项目已建立有效固定问集，或已完成知识材料入库并审批通过品牌事实卡。 */
    public function hasResearchEvidence(Project $project): bool
    {
        if (Schema::hasTable('ai_visibility_question_sets')
            && Schema::hasTable('ai_visibility_question_set_items')
            && DB::table('ai_visibility_question_sets as qs')
                ->join('ai_visibility_question_set_items as qsi', 'qsi.question_set_id', '=', 'qs.id')
                ->where('qs.tenant_id', $project->tenant_id)
                ->where('qs.project_id', $project->id)
                ->where('qs.status', 'active')
                ->exists()) {
            return true;
        }

        if (Schema::hasTable('knowledge_documents')
            && Schema::hasTable('project_brand_fact_cards')) {
            $hasReadyDoc = DB::table('knowledge_documents')
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)
                ->where('status', 'ready')
                ->exists();
            if ($hasReadyDoc && DB::table('project_brand_fact_cards')
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)
                ->where('review_status', 'approved')
                ->exists()) {
                return true;
            }
        }

        return false;
    }

    /** 本项目已产出官网只读技术体检、品牌事实幻觉核查或客户周期战报等策略诊断产物。 */
    public function hasStrategyEvidence(Project $project): bool
    {
        if (Schema::hasTable('project_site_audits')
            && DB::table('project_site_audits')
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)
                ->exists()) {
            return true;
        }

        if (Schema::hasTable('project_fact_audit_runs')
            && DB::table('project_fact_audit_runs')
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)
                ->where('checked_runs_count', '>', 0)
                ->exists()) {
            return true;
        }

        if (Schema::hasTable('project_periodic_reports')
            && DB::table('project_periodic_reports')
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)
                ->exists()) {
            return true;
        }

        return false;
    }

    /** 项目文章至少有一条状态为已发布、带公开访问地址的发布记录。 */
    public function firstPublishedAt(Project $project): ?Carbon
    {
        $articleScope = fn ($query) => $query
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id);

        $automatic = ArticlePublication::query()
            ->where('tenant_id', $project->tenant_id)
            ->whereHas('article', $articleScope)
            ->where('status', ArticlePublication::STATUS_PUBLISHED)
            ->whereHas('channel', fn ($query) => $query->where('type', '!=', PublishingChannel::TYPE_HOSTED_PAGE))
            ->whereNotNull('remote_url')
            ->where('remote_url', '!=', '')
            ->whereNotNull('published_at')
            ->min('published_at');

        $manual = ManualPublication::query()
            ->where('tenant_id', $project->tenant_id)
            ->whereHas('article', $articleScope)
            ->where('type', ManualPublication::TYPE_POST)
            ->where('status', ManualPublication::STATUS_COMPLETED)
            ->whereNotNull('completion_url')
            ->where('completion_url', '!=', '')
            ->whereNotNull('completed_at')
            ->min('completed_at');

        $dates = array_filter([$automatic, $manual]);

        return $dates === [] ? null : Carbon::parse(min($dates));
    }

    public function hasPostPublicationMonitoring(Project $project): bool
    {
        $publishedAt = $this->firstPublishedAt($project);
        if ($publishedAt === null) {
            return false;
        }

        if (AiVisibilityRun::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->where('status', AiVisibilityRun::STATUS_COMPLETED)
            ->where(static function ($query): void {
                $query->whereNull('search_performed')
                    ->orWhere('search_performed', true);
            })
            ->where('completed_at', '>', $publishedAt)
            ->exists()) {
            return true;
        }

        return SkillExecution::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->where('skill_id', 'yao-geo-effect-monitor')
            ->where('status', 'completed')
            ->where('updated_at', '>', $publishedAt)
            ->exists();
    }
}
