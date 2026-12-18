<?php

namespace App\Services\Geo;

use App\Models\Project;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * M2：项目级内容实体档案与 L1/L2 具名引语白名单服务（零模型费用）。
 *
 * 铁律：
 * - 独立存储在 projects.settings['content_entity_profile']；
 * - 绝不读写或修改 visibility_entity_config / brand_aliases / brand_domains / competitors / Project.brand_name，
 *   确保保存前后 AiVisibilityEntityConfigService::resolve() 的 entity_config_version 与 content_hash 逐字不变；
 * - 所有 URL 强制校验公开 http(s)、拒绝内嵌凭据、非 http(s) 协议与本地/私网地址；
 * - 具名引语仅允许 L1_verified 与 L2_draft_pending_confirm，且含“待确认/某专家”等未核实占位词不得标为 L1_verified。
 */
final class ProjectContentEntityProfileService
{
    public const MAX_ALTERNATE_NAMES = 10;

    public const MAX_SAME_AS_URLS = 15;

    public const MAX_ATTRIBUTED_QUOTES = 20;

    public const MARKET_DOMESTIC = 'domestic';

    public const MARKET_GLOBAL = 'global';

    public const MARKET_BILINGUAL = 'bilingual';

    public const TARGET_MARKETS = [
        self::MARKET_DOMESTIC,
        self::MARKET_GLOBAL,
        self::MARKET_BILINGUAL,
    ];

    public const QUOTE_TIER_L1 = 'L1_verified';

    public const QUOTE_TIER_L2 = 'L2_draft_pending_confirm';

    public const QUOTE_TIERS = [
        self::QUOTE_TIER_L1,
        self::QUOTE_TIER_L2,
    ];

    /**
     * 读取项目当前内容实体档案（未配置时返回干净默认结构，并附带只读合并别名）。
     *
     * @return array<string, mixed>
     */
    public function resolve(Project $project): array
    {
        $this->assertTenantOwnership($project);

        $settings = is_array($project->settings) ? $project->settings : [];
        $stored = is_array($settings['content_entity_profile'] ?? null)
            ? $settings['content_entity_profile']
            : [];

        $legalName = $this->cleanNullableString($stored['legal_name'] ?? null, 200);
        $alternateNames = $this->cleanStoredStringList($stored['alternate_names'] ?? [], self::MAX_ALTERNATE_NAMES, 120);
        $canonicalBaseUrl = $this->cleanStoredPublicUrl($stored['canonical_base_url'] ?? null);
        $brandLogo = $this->cleanStoredPublicUrl($stored['brand_logo'] ?? null);
        $officialSameAs = $this->cleanStoredUrlList($stored['official_same_as'] ?? [], self::MAX_SAME_AS_URLS);
        $contactPoint = $this->cleanStoredContactPoint($stored['contact_point'] ?? null);
        $pricingSummary = $this->cleanNullableString($stored['pricing_summary'] ?? null, 500);
        $targetMarket = in_array($stored['target_market'] ?? '', self::TARGET_MARKETS, true)
            ? (string) $stored['target_market']
            : self::MARKET_DOMESTIC;
        $attributedQuotes = $this->cleanStoredQuotes($stored['attributed_quotes'] ?? []);

        // 只读合并项目已确认品牌别名（不写回 visibility_entity_config）
        $confirmedAliases = $this->extractReadOnlyBrandAliases($project, $settings);
        $effectiveAlternateNames = $this->mergeUniqueStrings(
            [...$alternateNames, ...$confirmedAliases],
            [(string) ($project->brand_name ?? ''), (string) ($legalName ?? '')],
            20,
        );

        $hasConfiguredFields = $legalName !== null
            || $alternateNames !== []
            || $canonicalBaseUrl !== null
            || $brandLogo !== null
            || $officialSameAs !== []
            || $contactPoint !== null
            || $pricingSummary !== null
            || $attributedQuotes !== []
            || isset($stored['target_market']);

        return [
            'project_id' => (int) $project->id,
            'brand_name' => trim((string) ($project->brand_name ?? '')),
            'configured' => $hasConfiguredFields,
            'legal_name' => $legalName,
            'alternate_names' => $alternateNames,
            'effective_alternate_names' => $effectiveAlternateNames,
            'canonical_base_url' => $canonicalBaseUrl,
            'brand_logo' => $brandLogo,
            'official_same_as' => $officialSameAs,
            'contact_point' => $contactPoint,
            'pricing_summary' => $pricingSummary,
            'target_market' => $targetMarket,
            'attributed_quotes' => $attributedQuotes,
            'updated_at' => is_string($stored['updated_at'] ?? null) ? $stored['updated_at'] : null,
            'updated_by' => isset($stored['updated_by']) ? (int) $stored['updated_by'] : null,
        ];
    }

    /**
     * 校验并持久化项目内容实体档案至 projects.settings['content_entity_profile']。
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function save(Project $project, array $input, ?int $actorId = null): array
    {
        $this->assertTenantOwnership($project);

        $legalName = $this->validateNullableString($input['legal_name'] ?? null, 'legal_name', 200);
        $alternateNames = $this->validateStringList(
            $input['alternate_names'] ?? [],
            'alternate_names',
            self::MAX_ALTERNATE_NAMES,
            120,
        );
        $canonicalBaseUrl = $this->validateNullablePublicUrl($input['canonical_base_url'] ?? null, 'canonical_base_url');
        $brandLogo = $this->validateNullablePublicUrl($input['brand_logo'] ?? null, 'brand_logo');
        $officialSameAs = $this->validatePublicUrlList(
            $input['official_same_as'] ?? [],
            'official_same_as',
            self::MAX_SAME_AS_URLS,
        );
        $contactPoint = $this->validateContactPoint($input['contact_point'] ?? null);
        $pricingSummary = $this->validateNullableString($input['pricing_summary'] ?? null, 'pricing_summary', 500);

        $rawMarket = isset($input['target_market']) ? trim((string) $input['target_market']) : self::MARKET_DOMESTIC;
        if ($rawMarket === '') {
            $rawMarket = self::MARKET_DOMESTIC;
        }
        if (! in_array($rawMarket, self::TARGET_MARKETS, true)) {
            throw ValidationException::withMessages([
                'target_market' => '目标市场仅支持 domestic（国内）、global（出海英文）或 bilingual（中英双语）。',
            ]);
        }

        $attributedQuotes = $this->validateAttributedQuotes($input['attributed_quotes'] ?? []);

        $profilePayload = [
            'legal_name' => $legalName,
            'alternate_names' => $alternateNames,
            'canonical_base_url' => $canonicalBaseUrl,
            'brand_logo' => $brandLogo,
            'official_same_as' => $officialSameAs,
            'contact_point' => $contactPoint,
            'pricing_summary' => $pricingSummary,
            'target_market' => $rawMarket,
            'attributed_quotes' => $attributedQuotes,
            'updated_at' => now()->toIso8601String(),
            'updated_by' => $actorId,
        ];

        return DB::transaction(function () use ($project, $profilePayload): array {
            $locked = Project::query()
                ->where('tenant_id', $project->tenant_id)
                ->whereKey($project->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertTenantOwnership($locked);

            $settings = is_array($locked->settings) ? $locked->settings : [];
            $settings['content_entity_profile'] = $profilePayload;

            $locked->update([
                'settings' => $settings,
            ]);

            return $this->resolve($locked->fresh());
        });
    }

    /**
     * 校验单个公开 http(s) URL（拒绝非 http(s)、内嵌凭据、控制字符、localhost 及私网/保留 IP）。
     */
    public function validateNullablePublicUrl(mixed $raw, string $field): ?string
    {
        if ($raw === null) {
            return null;
        }
        if (! is_string($raw)) {
            throw ValidationException::withMessages([$field => 'URL 格式无效。']);
        }

        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        if (mb_strlen($trimmed, 'UTF-8') > 1000 || ! mb_check_encoding($trimmed, 'UTF-8')) {
            throw ValidationException::withMessages([$field => 'URL 长度不能超过 1000 个字符且须为有效 UTF-8。']);
        }

        if (preg_match('/[\x00-\x1F\x7F\s]/', $trimmed) === 1) {
            throw ValidationException::withMessages([$field => 'URL 不能包含空白或控制字符。']);
        }

        $asciiSafe = preg_replace_callback(
            '/[\x80-\xFF]/',
            static fn (array $m): string => sprintf('%%%02X', ord($m[0])),
            $trimmed,
        ) ?? $trimmed;

        $parts = parse_url($asciiSafe);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            throw ValidationException::withMessages([$field => '请输入完整的公开 http(s) 链接。']);
        }

        $scheme = strtolower((string) $parts['scheme']);
        if (! in_array($scheme, ['http', 'https'], true)) {
            throw ValidationException::withMessages([$field => '仅允许 http 或 https 协议的公开链接。']);
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw ValidationException::withMessages([$field => '公开链接严禁包含用户名或密码等内嵌凭据。']);
        }

        $host = strtolower(rawurldecode((string) $parts['host']));
        if ($host === '' || ! str_contains($host, '.') || $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')) {
            throw ValidationException::withMessages([$field => '链接域名必须为有效公开域名，不支持 localhost 或内网主机名。']);
        }

        if (
            filter_var($host, FILTER_VALIDATE_IP) !== false
            && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
        ) {
            throw ValidationException::withMessages([$field => '公开链接不支持私网或回环 IP 地址。']);
        }

        return $trimmed;
    }

    private function validateNullableString(mixed $raw, string $field, int $maxLen): ?string
    {
        if ($raw === null) {
            return null;
        }
        if (! is_string($raw) && ! is_numeric($raw)) {
            throw ValidationException::withMessages([$field => '字段必须为文本。']);
        }

        $trimmed = trim((string) $raw);
        if ($trimmed === '') {
            return null;
        }
        if (mb_strlen($trimmed, 'UTF-8') > $maxLen) {
            throw ValidationException::withMessages([$field => sprintf('长度不能超过 %d 个字符。', $maxLen)]);
        }

        return $trimmed;
    }

    /**
     * @return list<string>
     */
    private function validateStringList(mixed $rawList, string $field, int $maxItems, int $maxLen): array
    {
        if ($rawList === null || $rawList === '') {
            return [];
        }
        if (is_string($rawList)) {
            $rawList = preg_split('/[\r\n,，]+/u', $rawList) ?: [];
        }
        if (! is_array($rawList)) {
            throw ValidationException::withMessages([$field => '列表格式无效。']);
        }

        $out = [];
        $seen = [];
        foreach (array_values($rawList) as $idx => $item) {
            if (! is_string($item) && ! is_numeric($item)) {
                throw ValidationException::withMessages(["{$field}.{$idx}" => '列表条目必须为文本。']);
            }
            $val = trim((string) $item);
            if ($val === '') {
                continue;
            }
            if (mb_strlen($val, 'UTF-8') > $maxLen) {
                throw ValidationException::withMessages(["{$field}.{$idx}" => sprintf('单条不能超过 %d 个字符。', $maxLen)]);
            }
            $folded = mb_strtolower($val, 'UTF-8');
            if (isset($seen[$folded])) {
                continue;
            }
            $seen[$folded] = true;
            $out[] = $val;
        }

        if (count($out) > $maxItems) {
            throw ValidationException::withMessages([$field => sprintf('最多允许填写 %d 项。', $maxItems)]);
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private function validatePublicUrlList(mixed $rawList, string $field, int $maxItems): array
    {
        if ($rawList === null || $rawList === '') {
            return [];
        }
        if (is_string($rawList)) {
            $rawList = preg_split('/[\r\n]+/u', $rawList) ?: [];
        }
        if (! is_array($rawList)) {
            throw ValidationException::withMessages([$field => '链接列表格式无效。']);
        }

        $out = [];
        $seen = [];
        foreach (array_values($rawList) as $idx => $item) {
            if (! is_string($item)) {
                throw ValidationException::withMessages(["{$field}.{$idx}" => '链接条目必须为字符串。']);
            }
            if (trim($item) === '') {
                continue;
            }
            $validUrl = $this->validateNullablePublicUrl($item, "{$field}.{$idx}");
            if ($validUrl === null) {
                continue;
            }
            if (isset($seen[$validUrl])) {
                continue;
            }
            $seen[$validUrl] = true;
            $out[] = $validUrl;
        }

        if (count($out) > $maxItems) {
            throw ValidationException::withMessages([$field => sprintf('最多允许配置 %d 条官方链接。', $maxItems)]);
        }

        return $out;
    }

    /**
     * @return array{name: ?string, role: ?string, location: ?string, email: ?string, phone: ?string, url: ?string}|null
     */
    private function validateContactPoint(mixed $raw): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (! is_array($raw)) {
            throw ValidationException::withMessages(['contact_point' => '联系口径格式无效。']);
        }

        $name = $this->validateNullableString($raw['name'] ?? null, 'contact_point.name', 120);
        $role = $this->validateNullableString($raw['role'] ?? null, 'contact_point.role', 120);
        $location = $this->validateNullableString($raw['location'] ?? null, 'contact_point.location', 200);
        $email = $this->validateNullableString($raw['email'] ?? null, 'contact_point.email', 200);
        if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw ValidationException::withMessages(['contact_point.email' => '联系邮箱格式无效。']);
        }

        $phone = $this->validateNullableString($raw['phone'] ?? null, 'contact_point.phone', 60);
        if ($phone !== null && preg_match('/^[0-9+\-() \t]{5,60}$/', $phone) !== 1) {
            throw ValidationException::withMessages(['contact_point.phone' => '联系电话格式无效。']);
        }

        $url = $this->validateNullablePublicUrl($raw['url'] ?? null, 'contact_point.url');

        if ($name === null && $role === null && $location === null && $email === null && $phone === null && $url === null) {
            return null;
        }

        return [
            'name' => $name,
            'role' => $role,
            'location' => $location,
            'email' => $email,
            'phone' => $phone,
            'url' => $url,
        ];
    }

    /**
     * @return list<array{speaker: string, role: ?string, organization: ?string, quote: string, verification_tier: string, source_url: ?string}>
     */
    private function validateAttributedQuotes(mixed $rawQuotes): array
    {
        if ($rawQuotes === null || $rawQuotes === '') {
            return [];
        }
        if (! is_array($rawQuotes)) {
            throw ValidationException::withMessages(['attributed_quotes' => '具名引语列表格式无效。']);
        }
        if (count($rawQuotes) > self::MAX_ATTRIBUTED_QUOTES) {
            throw ValidationException::withMessages([
                'attributed_quotes' => sprintf('最多支持配置 %d 条具名引语。', self::MAX_ATTRIBUTED_QUOTES),
            ]);
        }

        $out = [];
        foreach (array_values($rawQuotes) as $idx => $item) {
            if (! is_array($item)) {
                throw ValidationException::withMessages(["attributed_quotes.{$idx}" => '引语条目必须为对象。']);
            }

            $speaker = $this->validateNullableString($item['speaker'] ?? null, "attributed_quotes.{$idx}.speaker", 120);
            $quote = $this->validateNullableString($item['quote'] ?? null, "attributed_quotes.{$idx}.quote", 800);
            if ($speaker === null) {
                throw ValidationException::withMessages(["attributed_quotes.{$idx}.speaker" => '具名引语必须填写发言人或发布机构名称。']);
            }
            if ($quote === null) {
                throw ValidationException::withMessages(["attributed_quotes.{$idx}.quote" => '引语正文不能为空。']);
            }

            $tier = trim((string) ($item['verification_tier'] ?? ''));
            if (! in_array($tier, self::QUOTE_TIERS, true)) {
                throw ValidationException::withMessages([
                    "attributed_quotes.{$idx}.verification_tier" => '引语核验等级仅允许 L1_verified（已核实可直引）或 L2_draft_pending_confirm（待客户确认草稿）。',
                ]);
            }

            $unverifiedPlaceholderPattern = '/(?:^|[\s\[【(（])(?:待确认|待核实|待补充|TBD|TODO)(?:[\s\]】)）]|$)/iu';
            $anonymousSpeakerPattern = '/^(?:某专家|某客户|某负责人|某总监|某工程师|匿名|未知发言人)$/u';
            if (
                $tier === self::QUOTE_TIER_L1
                && (
                    preg_match($unverifiedPlaceholderPattern, $quote) === 1
                    || preg_match($unverifiedPlaceholderPattern, $speaker) === 1
                    || preg_match($anonymousSpeakerPattern, $speaker) === 1
                )
            ) {
                throw ValidationException::withMessages([
                    "attributed_quotes.{$idx}.verification_tier" => '含“待确认/某专家/匿名”等未核实占位内容的引语不得标为 L1_verified，请改为 L2_draft_pending_confirm 或填写真实已核验引语。',
                ]);
            }

            $role = $this->validateNullableString($item['role'] ?? null, "attributed_quotes.{$idx}.role", 120);
            $organization = $this->validateNullableString($item['organization'] ?? null, "attributed_quotes.{$idx}.organization", 160);
            $sourceUrl = $this->validateNullablePublicUrl($item['source_url'] ?? null, "attributed_quotes.{$idx}.source_url");

            $out[] = [
                'speaker' => $speaker,
                'role' => $role,
                'organization' => $organization,
                'quote' => $quote,
                'verification_tier' => $tier,
                'source_url' => $sourceUrl,
            ];
        }

        return $out;
    }

    private function cleanNullableString(mixed $raw, int $maxLen): ?string
    {
        if (! is_string($raw) && ! is_numeric($raw)) {
            return null;
        }
        $trimmed = mb_substr(trim((string) $raw), 0, $maxLen, 'UTF-8');

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @return list<string>
     */
    private function cleanStoredStringList(mixed $raw, int $maxItems, int $maxLen): array
    {
        if (! is_array($raw)) {
            return [];
        }
        $out = [];
        $seen = [];
        foreach ($raw as $item) {
            $val = $this->cleanNullableString($item, $maxLen);
            if ($val === null) {
                continue;
            }
            $folded = mb_strtolower($val, 'UTF-8');
            if (isset($seen[$folded])) {
                continue;
            }
            $seen[$folded] = true;
            $out[] = $val;
            if (count($out) >= $maxItems) {
                break;
            }
        }

        return $out;
    }

    private function cleanStoredPublicUrl(mixed $raw): ?string
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }
        try {
            return $this->validateNullablePublicUrl($raw, 'url');
        } catch (ValidationException) {
            return null;
        }
    }

    /**
     * @return list<string>
     */
    private function cleanStoredUrlList(mixed $raw, int $maxItems): array
    {
        if (! is_array($raw)) {
            return [];
        }
        $out = [];
        $seen = [];
        foreach ($raw as $item) {
            $url = $this->cleanStoredPublicUrl($item);
            if ($url === null || isset($seen[$url])) {
                continue;
            }
            $seen[$url] = true;
            $out[] = $url;
            if (count($out) >= $maxItems) {
                break;
            }
        }

        return $out;
    }

    /**
     * @return array{name: ?string, role: ?string, location: ?string, email: ?string, phone: ?string, url: ?string}|null
     */
    private function cleanStoredContactPoint(mixed $raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }
        try {
            return $this->validateContactPoint($raw);
        } catch (ValidationException) {
            return null;
        }
    }

    /**
     * @return list<array{speaker: string, role: ?string, organization: ?string, quote: string, verification_tier: string, source_url: ?string}>
     */
    private function cleanStoredQuotes(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $item) {
            if (! is_array($item)) {
                continue;
            }
            $speaker = $this->cleanNullableString($item['speaker'] ?? null, 120);
            $quote = $this->cleanNullableString($item['quote'] ?? null, 800);
            $tier = (string) ($item['verification_tier'] ?? '');
            if ($speaker === null || $quote === null || ! in_array($tier, self::QUOTE_TIERS, true)) {
                continue;
            }
            $out[] = [
                'speaker' => $speaker,
                'role' => $this->cleanNullableString($item['role'] ?? null, 120),
                'organization' => $this->cleanNullableString($item['organization'] ?? null, 160),
                'quote' => $quote,
                'verification_tier' => $tier,
                'source_url' => $this->cleanStoredPublicUrl($item['source_url'] ?? null),
            ];
            if (count($out) >= self::MAX_ATTRIBUTED_QUOTES) {
                break;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return list<string>
     */
    private function extractReadOnlyBrandAliases(Project $project, array $settings): array
    {
        $vis = $settings['visibility_entity_config'] ?? null;
        if (is_array($vis) && ($vis['confirmed'] ?? false) === true && is_array($vis['brand_aliases'] ?? null)) {
            return $this->cleanStoredStringList($vis['brand_aliases'], 20, 120);
        }

        if (is_array($settings['brand_aliases'] ?? null)) {
            return $this->cleanStoredStringList($settings['brand_aliases'], 20, 120);
        }

        return [];
    }

    /**
     * @param  list<string>  $candidates
     * @param  list<string>  $exclude
     * @return list<string>
     */
    private function mergeUniqueStrings(array $candidates, array $exclude, int $maxItems): array
    {
        $seen = [];
        foreach ($exclude as $ex) {
            $trimmed = trim($ex);
            if ($trimmed !== '') {
                $seen[mb_strtolower($trimmed, 'UTF-8')] = true;
            }
        }

        $out = [];
        foreach ($candidates as $cand) {
            $trimmed = trim($cand);
            if ($trimmed === '') {
                continue;
            }
            $folded = mb_strtolower($trimmed, 'UTF-8');
            if (isset($seen[$folded])) {
                continue;
            }
            $seen[$folded] = true;
            $out[] = $trimmed;
            if (count($out) >= $maxItems) {
                break;
            }
        }

        return $out;
    }

    private function assertTenantOwnership(Project $project): void
    {
        $tenantId = TenantContext::id();
        if ($tenantId !== null && (int) $project->tenant_id !== (int) $tenantId) {
            abort(404);
        }
    }
}
