<?php

namespace App\Services\Geo\PublicationCheck;

use App\Models\Project;
use App\Services\Geo\AiVisibility\ProjectSourceRuleService;
use App\Services\Geo\AiVisibility\ThirdPartySourceClassifier;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * GEO-08B 一期：项目级已发公开链接快捷批量登记服务（零迁移、零模型调用）。
 *
 * 诚实与安全边界：
 *  - 严格仅允许登记合法的公开 http(s) URL（拒绝非 http(s)、凭据、IP/内网/回环主机名与超长地址）；
 *  - 按 ThirdPartySourceClassifier::normalizeUrlForMatching() 去重（剥离 utm/spm 等追踪参数）；
 *  - 严格隔离当前租户与当前项目，存储于 projects.settings['external_public_links']；
 *  - 仅登记真实外部已发公开链接，不伪造 AI 引用或抓取结果。
 */
final class ProjectExternalPublicLinkService
{
    public const MAX_LINKS = 100;

    public const MAX_BATCH_SIZE = 30;

    private const SETTINGS_KEY = 'external_public_links';

    private const SEQ_KEY = 'external_public_links_seq';

    public function __construct(
        private readonly ThirdPartySourceClassifier $classifier = new ThirdPartySourceClassifier,
        private readonly ProjectSourceRuleService $sourceRuleService = new ProjectSourceRuleService,
    ) {}

    /**
     * @return list<array{
     *   id: int,
     *   url: string,
     *   normalized_url: string,
     *   host: string,
     *   title: ?string,
     *   platform_category: string,
     *   platform_label: string,
     *   published_at: ?string,
     *   created_at: ?string
     * }>
     */
    public function list(Project $project): array
    {
        $this->assertTenantOwnership($project);

        return $this->readStoredLinks($project);
    }

    /**
     * @return array{
     *   id: int,
     *   url: string,
     *   normalized_url: string,
     *   host: string,
     *   title: ?string,
     *   platform_category: string,
     *   platform_label: string,
     *   published_at: ?string,
     *   created_at: ?string
     * }|null
     */
    public function find(Project $project, int $linkId): ?array
    {
        $this->assertTenantOwnership($project);
        if ($linkId <= 0) {
            return null;
        }

        foreach ($this->readStoredLinks($project) as $row) {
            if ($row['id'] === $linkId) {
                return $row;
            }
        }

        return null;
    }

    /**
     * 批量解析并登记已发公开链接。
     * 支持多行文本（`URL`、`URL | 标题` 或 `URL | 标题 | YYYY-MM-DD`）或结构化数组 entries。
     *
     * @param  string|list<array<string, mixed>>  $input
     * @return array<string, mixed>
     */
    public function batchImport(
        Project $project,
        int $userId,
        string|array $input,
        ?string $defaultPublishedAt = null,
    ): array {
        $this->assertTenantOwnership($project);

        $rawEntries = is_string($input) ? $this->parseMultilineInput($input) : $this->normalizeStructuredEntries($input);
        if ($rawEntries === []) {
            throw ValidationException::withMessages([
                'lines' => '请至少输入一条已公开发布的 http(s) 链接。',
            ]);
        }
        if (count($rawEntries) > self::MAX_BATCH_SIZE) {
            throw ValidationException::withMessages([
                'lines' => '单次最多批量登记 '.self::MAX_BATCH_SIZE.' 条公开链接，请分批提交。',
            ]);
        }

        $fallbackPublishedAt = $this->parseOptionalDate($defaultPublishedAt);
        $customRules = $this->sourceRuleService->rulesForClassifier($project);
        $nowIso = now()->toIso8601String();

        return DB::transaction(function () use (
            $project,
            $userId,
            $rawEntries,
            $fallbackPublishedAt,
            $customRules,
            $nowIso,
        ): array {
            $locked = Project::query()
                ->whereKey($project->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertTenantOwnership($locked);

            $settings = is_array($locked->settings) ? $locked->settings : [];
            $existing = $this->readStoredLinks($locked);
            $seq = max(
                0,
                (int) ($settings[self::SEQ_KEY] ?? 0),
                ...array_map(static fn (array $r): int => (int) $r['id'], $existing),
            );

            $seenNorm = [];
            foreach ($existing as $row) {
                $seenNorm[$row['normalized_url']] = true;
            }

            $added = [];
            $skippedDuplicate = 0;
            $rejected = [];

            foreach ($rawEntries as $idx => $entry) {
                $lineNo = $idx + 1;
                $rawUrl = trim((string) ($entry['url'] ?? ''));
                $validated = $this->validatePublicUrl($rawUrl);
                if (! $validated['ok']) {
                    $rejected[] = [
                        'line' => $lineNo,
                        'url' => mb_substr($rawUrl, 0, 200, 'UTF-8'),
                        'reason' => $validated['reason'],
                    ];
                    continue;
                }

                $normUrl = $validated['normalized_url'];
                if (isset($seenNorm[$normUrl])) {
                    $skippedDuplicate++;
                    continue;
                }

                if (count($existing) >= self::MAX_LINKS) {
                    $rejected[] = [
                        'line' => $lineNo,
                        'url' => mb_substr($rawUrl, 0, 200, 'UTF-8'),
                        'reason' => '单个项目最多快捷登记 '.self::MAX_LINKS.' 条公开链接。',
                    ];
                    continue;
                }

                $title = trim((string) ($entry['title'] ?? ''));
                $title = $title !== '' ? mb_substr($title, 0, 160, 'UTF-8') : null;
                $pubAt = $this->parseOptionalDate(is_string($entry['published_at'] ?? null) ? $entry['published_at'] : null)
                    ?? $fallbackPublishedAt
                    ?? $nowIso;

                $classified = $this->classifier->classify($validated['host'], 'third_party', null, $customRules);

                $seq++;
                $record = [
                    'id' => $seq,
                    'url' => $validated['url'],
                    'normalized_url' => $normUrl,
                    'host' => $validated['host'],
                    'title' => $title,
                    'platform_category' => $classified['category_key'],
                    'platform_label' => $classified['platform_label'],
                    'published_at' => $pubAt,
                    'created_at' => $nowIso,
                    'created_by' => $userId,
                ];

                $existing[] = $record;
                $seenNorm[$normUrl] = true;
                $added[] = $record;
            }

            if ($added === [] && $skippedDuplicate === 0 && $rejected !== []) {
                throw ValidationException::withMessages([
                    'lines' => $rejected[0]['reason'].'（第 '.$rejected[0]['line'].' 行）',
                ]);
            }

            $settings[self::SETTINGS_KEY] = $existing;
            $settings[self::SEQ_KEY] = $seq;
            $locked->update(['settings' => $settings]);

            return [
                'added' => $added,
                'added_count' => count($added),
                'skipped_duplicate_count' => $skippedDuplicate,
                'rejected' => $rejected,
                'total_external_links' => count($existing),
            ];
        });
    }

    /**
     * 删除一条快捷登记的公开链接。
     *
     * @return array{deleted: bool, total_external_links: int}
     */
    public function delete(Project $project, int $linkId): array
    {
        $this->assertTenantOwnership($project);
        if ($linkId <= 0) {
            abort(404);
        }

        return DB::transaction(function () use ($project, $linkId): array {
            $locked = Project::query()
                ->whereKey($project->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertTenantOwnership($locked);

            $settings = is_array($locked->settings) ? $locked->settings : [];
            $existing = $this->readStoredLinks($locked);
            $next = array_values(array_filter(
                $existing,
                static fn (array $r): bool => $r['id'] !== $linkId,
            ));

            if (count($next) === count($existing)) {
                abort(404);
            }

            $settings[self::SETTINGS_KEY] = $next;
            $locked->update(['settings' => $settings]);

            return [
                'deleted' => true,
                'total_external_links' => count($next),
            ];
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readStoredLinks(Project $project): array
    {
        $settings = is_array($project->settings) ? $project->settings : [];
        $stored = $settings[self::SETTINGS_KEY] ?? [];
        if (! is_array($stored)) {
            return [];
        }

        $out = [];
        foreach ($stored as $row) {
            if (! is_array($row)) {
                continue;
            }
            $id = (int) ($row['id'] ?? 0);
            $url = trim((string) ($row['url'] ?? ''));
            $norm = $this->classifier->normalizeUrlForMatching($url);
            if ($id <= 0 || $url === '' || $norm === null) {
                continue;
            }
            $host = $this->classifier->normalizeHost((string) ($row['host'] ?? (parse_url($url, PHP_URL_HOST) ?: '')));
            $out[] = [
                'id' => $id,
                'url' => $url,
                'normalized_url' => $norm,
                'host' => $host,
                'title' => is_string($row['title'] ?? null) && trim($row['title']) !== '' ? trim($row['title']) : null,
                'platform_category' => is_string($row['platform_category'] ?? null) ? $row['platform_category'] : ThirdPartySourceClassifier::CAT_OTHER_THIRD_PARTY,
                'platform_label' => is_string($row['platform_label'] ?? null) ? $row['platform_label'] : '独立第三方站点',
                'published_at' => is_string($row['published_at'] ?? null) ? $row['published_at'] : null,
                'created_at' => is_string($row['created_at'] ?? null) ? $row['created_at'] : null,
            ];
        }

        return $out;
    }

    /**
     * @return list<array{url: string, title: ?string, published_at: ?string}>
     */
    private function parseMultilineInput(string $raw): array
    {
        $lines = preg_split('/\r?\n/', $raw) ?: [];
        $entries = [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }
            $parts = array_map('trim', explode('|', $trimmed, 3));
            $entries[] = [
                'url' => $parts[0] ?? '',
                'title' => isset($parts[1]) && $parts[1] !== '' ? $parts[1] : null,
                'published_at' => isset($parts[2]) && $parts[2] !== '' ? $parts[2] : null,
            ];
        }

        return $entries;
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @return list<array{url: string, title: ?string, published_at: ?string}>
     */
    private function normalizeStructuredEntries(array $entries): array
    {
        $out = [];
        foreach ($entries as $item) {
            if (! is_array($item)) {
                continue;
            }
            $url = trim((string) ($item['url'] ?? ''));
            if ($url === '') {
                continue;
            }
            $out[] = [
                'url' => $url,
                'title' => is_string($item['title'] ?? null) && trim($item['title']) !== '' ? trim($item['title']) : null,
                'published_at' => is_string($item['published_at'] ?? null) && trim($item['published_at']) !== '' ? trim($item['published_at']) : null,
            ];
        }

        return $out;
    }

    /**
     * @return array{ok: true, url: string, normalized_url: string, host: string}|array{ok: false, reason: string}
     */
    private function validatePublicUrl(string $rawUrl): array
    {
        if ($rawUrl === '' || strlen($rawUrl) > 2000 || preg_match('/[\x00-\x1F\x7F\s]/', $rawUrl) === 1) {
            return ['ok' => false, 'reason' => '链接格式无效或包含空白/控制字符，请填写完整 http(s) 公开地址。'];
        }

        $parts = parse_url($rawUrl);
        if (! is_array($parts)) {
            return ['ok' => false, 'reason' => '无法解析该链接，请填写完整 http(s) 公开地址。'];
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true)) {
            return ['ok' => false, 'reason' => '仅允许登记公开的 http:// 或 https:// 链接。'];
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return ['ok' => false, 'reason' => '链接不得包含账号或密码信息。'];
        }

        $rawHost = strtolower(trim((string) ($parts['host'] ?? ''), '.'));
        if (
            $rawHost === ''
            || $rawHost === 'localhost'
            || str_ends_with($rawHost, '.localhost')
            || str_ends_with($rawHost, '.local')
            || str_ends_with($rawHost, '.internal')
            || filter_var($rawHost, FILTER_VALIDATE_IP) !== false
            || ! str_contains($rawHost, '.')
        ) {
            return ['ok' => false, 'reason' => '仅允许登记公网域名链接，不接受本机、内网或 IP 地址。'];
        }

        $normUrl = $this->classifier->normalizeUrlForMatching($rawUrl);
        if ($normUrl === null) {
            return ['ok' => false, 'reason' => '链接未能通过公开 URL 规范化校验。'];
        }

        return [
            'ok' => true,
            'url' => $rawUrl,
            'normalized_url' => $normUrl,
            'host' => $this->classifier->normalizeHost($rawHost),
        ];
    }

    private function parseOptionalDate(?string $raw): ?string
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse(trim($raw))->toIso8601String();
        } catch (Throwable) {
            return null;
        }
    }

    private function assertTenantOwnership(Project $project): void
    {
        $tenantId = TenantContext::id();
        if ($tenantId !== null && (int) $project->tenant_id !== (int) $tenantId) {
            abort(404);
        }
    }
}
