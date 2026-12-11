<?php

namespace App\Services\Geo\AiVisibility;

use App\Models\Project;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * GEO-02B：项目级自定义第三方信源域名归类规则服务（零额外迁移、零模型调用）。
 *
 * 原则：
 *  - 严格隔离当前租户与当前项目（存储于 projects.settings['third_party_source_rules']）；
 *  - 仅允许映射到 ThirdPartySourceClassifier::CUSTOMIZABLE_CATEGORIES（禁止自定义规则冒充品牌官网或竞品官网）；
 *  - 支持批量全量保存、单域名快捷收编（upsertOne）与单域名移除（deleteByDomain），保留架构对未来区域规则包的开放性。
 */
final class ProjectSourceRuleService
{
    public const MAX_RULES = 100;

    private const SETTINGS_KEY = 'third_party_source_rules';

    public function __construct(
        private readonly ThirdPartySourceClassifier $classifier = new ThirdPartySourceClassifier,
    ) {}

    /**
     * @return array{
     *   project_id: int,
     *   rules: list<array{domain: string, category_key: string, category_label: string, platform_label: string, updated_at: ?string}>,
     *   categories: list<array{category_key: string, category_label: string}>,
     *   max_rules: int
     * }
     */
    public function list(Project $project): array
    {
        $this->assertTenantOwnership($project);

        $rules = $this->readStoredRules($project);

        return [
            'project_id' => (int) $project->id,
            'rules' => $rules,
            'categories' => ThirdPartySourceClassifier::customizableCategories(),
            'max_rules' => self::MAX_RULES,
        ];
    }

    /**
     * 供 ThirdPartySourceClassifier::classify() 消费的精简规则清单。
     *
     * @return list<array{domain: string, category_key: string, platform_label: string}>
     */
    public function rulesForClassifier(Project $project): array
    {
        $this->assertTenantOwnership($project);

        return array_map(
            static fn (array $r): array => [
                'domain' => $r['domain'],
                'category_key' => $r['category_key'],
                'platform_label' => $r['platform_label'],
            ],
            $this->readStoredRules($project),
        );
    }

    /**
     * 覆盖保存项目级全部自定义信源规则。
     *
     * @param  list<array<string, mixed>>  $rawRules
     * @return array<string, mixed>
     */
    public function saveAll(Project $project, int $userId, array $rawRules): array
    {
        $this->assertTenantOwnership($project);

        if (count($rawRules) > self::MAX_RULES) {
            throw ValidationException::withMessages([
                'rules' => '单个项目最多配置 '.self::MAX_RULES.' 条自定义信源规则。',
            ]);
        }

        $now = now()->toIso8601String();
        $normalized = [];
        $seen = [];

        foreach (array_values($rawRules) as $idx => $item) {
            if (! is_array($item)) {
                throw ValidationException::withMessages([
                    "rules.{$idx}" => '自定义规则项格式不正确。',
                ]);
            }
            $rule = $this->validateSingleRule($item, "rules.{$idx}.", $now, $userId);
            if (isset($seen[$rule['domain']])) {
                throw ValidationException::withMessages([
                    "rules.{$idx}.domain" => '域名 '.$rule['domain'].' 在提交列表中重复。',
                ]);
            }
            $seen[$rule['domain']] = true;
            $normalized[] = $rule;
        }

        return DB::transaction(function () use ($project, $normalized): array {
            $locked = Project::query()
                ->whereKey($project->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertTenantOwnership($locked);

            $settings = is_array($locked->settings) ? $locked->settings : [];
            $settings[self::SETTINGS_KEY] = $normalized;
            $locked->update(['settings' => $settings]);

            return $this->list($locked->fresh());
        });
    }

    /**
     * 新增或更新单条域名归类规则（用于未归类高频域名一键收编）。
     *
     * @param  array<string, mixed>  $rawRule
     * @return array<string, mixed>
     */
    public function upsertOne(Project $project, int $userId, array $rawRule): array
    {
        $this->assertTenantOwnership($project);

        $now = now()->toIso8601String();
        $rule = $this->validateSingleRule($rawRule, '', $now, $userId);

        return DB::transaction(function () use ($project, $rule): array {
            $locked = Project::query()
                ->whereKey($project->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertTenantOwnership($locked);

            $settings = is_array($locked->settings) ? $locked->settings : [];
            $existing = $this->readStoredRules($locked);
            $updated = false;
            $next = [];

            foreach ($existing as $item) {
                if ($item['domain'] === $rule['domain']) {
                    $next[] = $rule;
                    $updated = true;
                } else {
                    $next[] = $item;
                }
            }

            if (! $updated) {
                if (count($next) >= self::MAX_RULES) {
                    throw ValidationException::withMessages([
                        'domain' => '单个项目最多配置 '.self::MAX_RULES.' 条自定义信源规则。',
                    ]);
                }
                $next[] = $rule;
            }

            $settings[self::SETTINGS_KEY] = $next;
            $locked->update(['settings' => $settings]);

            return $this->list($locked->fresh());
        });
    }

    /**
     * 移除单条项目级自定义域名规则。
     *
     * @return array<string, mixed>
     */
    public function deleteByDomain(Project $project, string $rawDomain): array
    {
        $this->assertTenantOwnership($project);

        $domain = $this->normalizeRuleDomain($rawDomain, 'domain');

        return DB::transaction(function () use ($project, $domain): array {
            $locked = Project::query()
                ->whereKey($project->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertTenantOwnership($locked);

            $settings = is_array($locked->settings) ? $locked->settings : [];
            $existing = $this->readStoredRules($locked);
            $next = array_values(array_filter(
                $existing,
                static fn (array $item): bool => $item['domain'] !== $domain,
            ));

            $settings[self::SETTINGS_KEY] = $next;
            $locked->update(['settings' => $settings]);

            return $this->list($locked->fresh());
        });
    }

    /**
     * @return list<array{domain: string, category_key: string, category_label: string, platform_label: string, updated_at: ?string}>
     */
    private function readStoredRules(Project $project): array
    {
        $settings = is_array($project->settings) ? $project->settings : [];
        $stored = $settings[self::SETTINGS_KEY] ?? [];
        if (! is_array($stored)) {
            return [];
        }

        $out = [];
        $seen = [];
        foreach ($stored as $row) {
            if (! is_array($row)) {
                continue;
            }
            $domain = $this->classifier->normalizeHost((string) ($row['domain'] ?? ''));
            $category = (string) ($row['category_key'] ?? '');
            if ($domain === '' || isset($seen[$domain]) || ! in_array($category, ThirdPartySourceClassifier::CUSTOMIZABLE_CATEGORIES, true)) {
                continue;
            }
            $seen[$domain] = true;
            $label = trim((string) ($row['platform_label'] ?? ''));
            $out[] = [
                'domain' => $domain,
                'category_key' => $category,
                'category_label' => ThirdPartySourceClassifier::categoryLabel($category),
                'platform_label' => $label !== '' ? mb_substr($label, 0, 40, 'UTF-8') : $domain,
                'updated_at' => is_string($row['updated_at'] ?? null) ? $row['updated_at'] : null,
            ];
            if (count($out) >= self::MAX_RULES) {
                break;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array{domain: string, category_key: string, category_label: string, platform_label: string, updated_at: string, updated_by: int}
     */
    private function validateSingleRule(array $raw, string $fieldPrefix, string $now, int $userId): array
    {
        $domain = $this->normalizeRuleDomain((string) ($raw['domain'] ?? ''), $fieldPrefix.'domain');
        $category = trim((string) ($raw['category_key'] ?? ''));

        if (! in_array($category, ThirdPartySourceClassifier::CUSTOMIZABLE_CATEGORIES, true)) {
            throw ValidationException::withMessages([
                $fieldPrefix.'category_key' => '请选择合法的第三方信源分类（品牌官网与竞品官网请在「实体配置」中维护）。',
            ]);
        }

        $label = trim((string) ($raw['platform_label'] ?? ''));
        if (mb_strlen($label, 'UTF-8') > 40) {
            throw ValidationException::withMessages([
                $fieldPrefix.'platform_label' => '平台显示名称不能超过 40 个字符。',
            ]);
        }

        return [
            'domain' => $domain,
            'category_key' => $category,
            'category_label' => ThirdPartySourceClassifier::categoryLabel($category),
            'platform_label' => $label !== '' ? $label : $domain,
            'updated_at' => $now,
            'updated_by' => $userId,
        ];
    }

    private function normalizeRuleDomain(string $raw, string $errorField): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            throw ValidationException::withMessages([
                $errorField => '域名不能为空。',
            ]);
        }

        $candidate = $trimmed;
        if (str_contains($trimmed, '://')) {
            $parts = parse_url($trimmed);
            if (! is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
                throw ValidationException::withMessages([
                    $errorField => '请填写标准域名（例如 media.example.com），不要包含端口或账号信息。',
                ]);
            }
            $path = (string) ($parts['path'] ?? '');
            if (($path !== '' && $path !== '/') || isset($parts['query']) || isset($parts['fragment'])) {
                throw ValidationException::withMessages([
                    $errorField => '信源规则按域名生效，请仅填写域名而不要携带具体页面路径或参数。',
                ]);
            }
            $candidate = (string) $parts['host'];
        } elseif (preg_match('/[\/\s:?#]/', $trimmed) === 1) {
            throw ValidationException::withMessages([
                $errorField => '请仅填写标准域名（例如 media.example.com），不要包含路径、端口或空格。',
            ]);
        }

        $normalized = $this->classifier->normalizeHost($candidate);
        if (
            $normalized === ''
            || strlen($normalized) > 190
            || filter_var($normalized, FILTER_VALIDATE_IP) !== false
            || ! str_contains($normalized, '.')
            || preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $normalized) !== 1
        ) {
            throw ValidationException::withMessages([
                $errorField => '域名格式无效（示例：media.example.com），不接受 IP 地址或非法主机名。',
            ]);
        }

        return $normalized;
    }

    private function assertTenantOwnership(Project $project): void
    {
        $tenantId = TenantContext::id();
        if ($tenantId !== null && (int) $project->tenant_id !== (int) $tenantId) {
            abort(404);
        }
    }
}
