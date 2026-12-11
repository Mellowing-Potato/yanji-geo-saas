<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_monitoring_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();

            $table->boolean('enabled')->default(false);
            $table->string('cadence', 20)->default('weekly'); // weekly | biweekly
            $table->string('timezone', 64)->default('Asia/Shanghai');
            $table->string('status', 32)->default('paused'); // active | paused | circuit_broken
            $table->string('circuit_broken_reason', 500)->nullable();
            $table->timestamp('circuit_broken_at')->nullable();

            $table->boolean('run_visibility_sampling')->default(false);
            $table->unsignedBigInteger('question_set_id')->nullable();
            $table->json('connection_ids')->nullable();
            $table->unsignedTinyInteger('sample_count')->default(1);
            $table->unsignedInteger('max_calls_per_run')->default(30);
            $table->unsignedTinyInteger('circuit_breaker_unknown_threshold')->default(2);

            $table->boolean('run_publication_drift_checks')->default(true);
            $table->unsignedTinyInteger('mention_drop_threshold_pct')->default(15);

            $table->string('webhook_channel', 32)->nullable(); // feishu | dingtalk | wecom | generic
            $table->text('webhook_url_encrypted')->nullable();

            $table->timestamp('last_run_at')->nullable();
            $table->json('last_run_summary')->nullable();
            $table->timestamp('next_run_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'project_id'], 'pms_tenant_project_unique');
            $table->index(['enabled', 'status', 'next_run_at'], 'pms_due_scan_idx');
        });

        Schema::create('project_monitoring_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('schedule_id')->nullable()->constrained('project_monitoring_schedules')->nullOnDelete();

            $table->string('alert_type', 48);
            $table->string('severity', 16)->default('medium'); // high | medium | info
            $table->string('title', 200);
            $table->text('summary');
            $table->json('payload');

            $table->string('webhook_status', 24)->default('not_configured'); // not_configured | sent | failed | blocked
            $table->string('webhook_error', 300)->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->foreignId('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('detected_at');
            $table->timestamps();

            $table->index(['tenant_id', 'project_id', 'detected_at'], 'pma_tenant_proj_detected');
            $table->index(['tenant_id', 'project_id', 'acknowledged_at'], 'pma_tenant_proj_ack');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_monitoring_alerts');
        Schema::dropIfExists('project_monitoring_schedules');
    }
};
