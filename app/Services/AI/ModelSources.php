<?php

namespace App\Services\AI;

use App\Models\KnowledgeDocument;
use App\Models\ModelConnectionProfile;
use App\Models\ModelSlotBinding;
use App\Models\Tenant;
use App\Models\TenantAiKey;
use App\Services\Outbound\MagpieRequestScope;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class ModelSources
{
    private const KNOWN_1024_EMBEDDING_MODELS = [
        'qwen3.7-text-embedding',
        'qwen3.7-text-embedding-flash',
        'text-embedding-v4',
        'text-embedding-v3',
        'embedding-3',
        'text-embedding-3-small',
        'text-embedding-3-large',
        'bge-m3',
    ];

    public function __construct(private readonly MagpieTargets $targets, private readonly MagpieGateway $gateway) {}

    public function profile(int $id, int $tenantId): ?ModelConnectionProfile
    {
        if ($tenantId !== TenantContext::id()) {
            return null;
        }

        return ModelConnectionProfile::query()->where('tenant_id', $tenantId)->find($id);
    }

    public function selection(string $slot, int $tenantId): ?ModelSlotBinding
    {
        // Scope both the binding and its profile by workspace. An explicit lookup is
        // also used by callers of the legacy resolver which pass a workspace ID.
        return ModelSlotBinding::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('slot', $slot)->first();
    }

    public function listing(): array
    {
        $tenantId = $this->workspace();
        $profiles = ModelConnectionProfile::query()->where('tenant_id', $tenantId)->orderBy('slot')->get();
        $bindings = ModelSlotBinding::query()->where('tenant_id', $tenantId)->get()->keyBy('slot');
        $current = [];
        foreach (ModelSlotBinding::SLOTS as $slot) {
            $current[$slot] = $this->publicBinding($bindings->get($slot));
        }

        $cachedCatalogs = [];
        foreach ($profiles as $profile) {
            $cached = $this->gateway->cachedDirectory($profile);
            if ($cached !== null) {
                $cachedCatalogs[(string) $profile->id] = $cached;
            }
        }

        return [
            'targets' => $this->targets->available(),
            'profiles' => $profiles->map($this->publicProfile(...))->all(),
            'bindings' => $current,
            'cached_catalogs' => $cachedCatalogs,
            'direct_active' => [
                'text' => $this->hasActiveDirectBinding('text', $tenantId),
                'vision' => $this->hasActiveDirectBinding('vision', $tenantId),
                'image' => $this->hasActiveDirectBinding('image', $tenantId),
                'embedding' => $this->hasActiveDirectBinding('embedding', $tenantId),
            ],
        ];
    }

    public function save(array $input, ?int $id = null): ModelConnectionProfile
    {
        $tenantId = $this->workspace();

        return DB::transaction(function () use ($tenantId, $input, $id): ModelConnectionProfile {
            $this->lockWorkspace($tenantId);
            $profile = $id === null ? new ModelConnectionProfile : $this->requireProfile($id);
            $data = Validator::make($input, [
                'slot' => [$id === null ? 'required' : 'sometimes', Rule::in(ModelSlotBinding::SLOTS)],
                'target_alias' => [$id === null ? 'required' : 'sometimes', 'string', 'max:100'],
                'label' => ['nullable', 'string', 'max:100'],
                'model' => ['nullable', fn ($attribute, $value, $fail) => ModelConnectionProfile::validModelId($value)
                    ?: $fail('模型 ID 无效。')],
                'api_key' => ['nullable', 'string', 'max:4096'],
                'enabled' => ['sometimes', 'boolean'],
                'revision' => ['sometimes', 'integer', 'min:1'],
            ])->validate();
            $this->checkRevision($profile, $data['revision'] ?? null);
            $slot = $data['slot'] ?? $profile->slot;
            if ($profile->exists && $profile->slot !== $slot) {
                throw ValidationException::withMessages(['slot' => '不能更改已保存连接的模型用途。']);
            }
            if (! $profile->exists && ModelConnectionProfile::query()->where('tenant_id', $tenantId)->where('slot', $slot)->exists()) {
                throw ValidationException::withMessages(['slot' => '此用途已有已保存的 Magpie 配置。']);
            }

            $target = $this->targets->forTenant($data['target_alias'] ?? $profile->target_alias);
            $sameConnection = $profile->exists && $profile->target_alias === $target->alias
                && $profile->base_url === $target->baseUrl && $profile->auth_mode === $target->authMode;
            $newKey = $data['api_key'] ?? null;
            if ($target->authMode === 'gateway_key') {
                try {
                    $canReuseKey = $sameConnection && $profile->target_revision === $target->revision;
                    MagpieRequestScope::gatewayCredential($newKey ?? ($canReuseKey ? $profile->credential : null));
                } catch (MagpieException $e) {
                    throw ValidationException::withMessages(['api_key' => $e->getMessage()]);
                }
                if ($newKey !== null && (! $sameConnection || $newKey !== $profile->credential)) {
                    $profile->credential = $newKey;
                }
            } else {
                if ($newKey !== null) {
                    throw ValidationException::withMessages(['api_key' => '此目标使用部署授权的本机身份，请清空网关 Key。']);
                }
                $profile->credential = null;
            }

            $profile->fill([
                'tenant_id' => $tenantId,
                'slot' => $slot,
                'provider' => 'magpie',
                'label' => array_key_exists('label', $data) ? $data['label'] : $profile->label,
                'target_alias' => $target->alias,
                'target_revision' => $target->revision,
                'base_url' => $target->baseUrl,
                'model' => array_key_exists('model', $data) ? $data['model'] : ($sameConnection ? $profile->model : null),
                'auth_mode' => $target->authMode,
                'enabled' => $data['enabled'] ?? $profile->enabled ?? true,
            ]);
            if (! $profile->exists || $profile->isDirty()) {
                $profile->revision = (int) $profile->revision + 1;
                $profile->save();
            }

            return $profile;
        });
    }

    public function bind(string $slot, array $input): ModelSlotBinding
    {
        abort_unless(in_array($slot, ModelSlotBinding::SLOTS, true), 404);
        $tenantId = $this->workspace();
        $data = Validator::make($input, [
            'source_type' => ['required', Rule::in(['legacy', 'profile', 'disabled'])],
            'profile_id' => ['required_if:source_type,profile', 'prohibited_unless:source_type,profile', 'integer', 'min:1'],
            'revision' => ['sometimes', 'integer', 'min:1'],
            'verification_token' => ['nullable', 'string', 'max:100'],
        ])->validate();

        $profile = null;
        if ($data['source_type'] === 'profile') {
            $profile = $this->requireProfile((int) $data['profile_id']);
            abort_unless($profile->slot === $slot, 404);
            $this->checkRevision($profile, $data['revision'] ?? null);
            $this->gateway->model($profile);
            if ($slot === 'embedding') {
                $this->assertMagpieEmbeddingProof($tenantId, $profile, $data['verification_token'] ?? null);
            }
        }

        // No network calls under the workspace lock. Recheck the profile after the
        // live directory returns so a late result cannot activate a changed profile.
        return DB::transaction(function () use ($tenantId, $slot, $data, $profile): ModelSlotBinding {
            $this->lockWorkspace($tenantId);
            if ($profile !== null) {
                $current = $this->requireProfile($profile->id);
                $this->checkRevision($current, $profile->revision);
                $target = $this->targets->forTenant($current->target_alias);
                abort_unless($current->target_revision === $target->revision, 409, 'Magpie 的部署设置已修改，请重新保存连接。');
                if ($slot === 'embedding') {
                    $tenant = Tenant::query()->findOrFail($tenantId);
                    $identity = EmbeddingModelPolicy::identity('magpie', (string) $current->model);
                    app(EmbeddingModelPolicy::class)->assertChangeAllowed($tenant, $identity);
                    if (! KnowledgeDocument::withoutGlobalScopes()->where('tenant_id', $tenantId)->exists()) {
                        $settings = $tenant->settings ?? [];
                        $settings['knowledge_embedding_identity'] = $identity;
                        $tenant->update(['settings' => $settings]);
                    }
                }
            }

            return ModelSlotBinding::query()->updateOrCreate(['tenant_id' => $tenantId, 'slot' => $slot], [
                'source_type' => $data['source_type'],
                'profile_id' => $profile?->id,
            ]);
        });
    }

    /**
     * 一次启用 Magpie 到文本模型，并按需同步启用识图与生图用途（不覆盖已配置的第三方直连）。
     *
     * @return array<string, mixed>
     */
    public function applyAll(array $input): array
    {
        $tenantId = $this->workspace();
        $data = Validator::make($input, [
            'target_alias' => ['required', 'string', 'max:100'],
            'model' => ['required', fn ($attribute, $value, $fail) => ModelConnectionProfile::validModelId($value)
                ?: $fail('模型 ID 无效。')],
            'api_key' => ['nullable', 'string', 'max:4096'],
            'label' => ['nullable', 'string', 'max:100'],
            'sync_slots' => ['sometimes', 'array'],
            'sync_slots.*' => [Rule::in(['vision', 'image', 'embedding'])],
            'overwrite_direct' => ['sometimes', 'boolean'],
        ])->validate();

        $syncSlots = array_values(array_unique($data['sync_slots'] ?? ['vision', 'image', 'embedding']));
        $overwriteDirect = (bool) ($data['overwrite_direct'] ?? false);

        $existingText = ModelConnectionProfile::query()->where('tenant_id', $tenantId)->where('slot', 'text')->first();
        $basePayload = [
            'target_alias' => $data['target_alias'],
            'model' => $data['model'],
            'enabled' => true,
        ];
        if (array_key_exists('label', $data)) {
            $basePayload['label'] = $data['label'];
        }
        if (array_key_exists('api_key', $data) && $data['api_key'] !== null && $data['api_key'] !== '') {
            $basePayload['api_key'] = $data['api_key'];
        }

        $textProfile = $this->save($basePayload + ['slot' => 'text'], $existingText?->id);
        $chatDirectory = $this->gateway->directory($textProfile, refresh: true);
        $this->bind('text', [
            'source_type' => 'profile',
            'profile_id' => $textProfile->id,
            'revision' => $textProfile->revision,
        ]);

        $applied = ['text'];
        $skipped = [];
        $sharedCredential = $textProfile->auth_mode === 'gateway_key' ? $textProfile->credential : null;

        if (in_array('vision', $syncSlots, true)) {
            if (! $overwriteDirect && $this->hasActiveDirectBinding('vision', $tenantId)) {
                $skipped['vision'] = '保留现有第三方直连识图模型。';
            } elseif (! $overwriteDirect && $this->selection('vision', $tenantId)?->source_type === 'disabled') {
                $skipped['vision'] = '保留已停用的识图模型设置。';
            } else {
                $visionModel = $this->pickVisionModel($chatDirectory['models'], (string) $data['model']);
                if ($visionModel === null) {
                    $skipped['vision'] = '当前 Magpie 目录中未发现支持图片输入的模型。';
                } else {
                    $existingVision = ModelConnectionProfile::query()->where('tenant_id', $tenantId)->where('slot', 'vision')->first();
                    $visionPayload = [
                        'slot' => 'vision',
                        'target_alias' => $data['target_alias'],
                        'model' => $visionModel,
                        'enabled' => true,
                    ];
                    if ($sharedCredential !== null) {
                        $visionPayload['api_key'] = $sharedCredential;
                    }
                    $visionProfile = $this->save($visionPayload, $existingVision?->id);
                    $this->bind('vision', [
                        'source_type' => 'profile',
                        'profile_id' => $visionProfile->id,
                        'revision' => $visionProfile->revision,
                    ]);
                    $applied[] = 'vision';
                }
            }
        }

        if (in_array('image', $syncSlots, true)) {
            if (! $overwriteDirect && $this->hasActiveDirectBinding('image', $tenantId)) {
                $skipped['image'] = '保留现有第三方直连生图模型。';
            } elseif (! $overwriteDirect && $this->selection('image', $tenantId)?->source_type === 'disabled') {
                $skipped['image'] = '保留已停用的生图模型设置。';
            } else {
                $existingImage = ModelConnectionProfile::query()->where('tenant_id', $tenantId)->where('slot', 'image')->first();
                $probeProfile = $existingImage;
                $createdTempProfile = false;
                if ($probeProfile === null || $probeProfile->target_alias !== $data['target_alias'] || ! $probeProfile->enabled) {
                    $probePayload = [
                        'slot' => 'image',
                        'target_alias' => $data['target_alias'],
                        'model' => $existingImage?->model ?: MagpieGateway::IMAGE_AUTO_MODEL,
                        'enabled' => true,
                    ];
                    if ($sharedCredential !== null) {
                        $probePayload['api_key'] = $sharedCredential;
                    }
                    $probeProfile = $this->save($probePayload, $existingImage?->id);
                    $createdTempProfile = $existingImage === null;
                }
                try {
                    $imageDirectory = $this->gateway->directory($probeProfile, refresh: true);
                    $pickedImage = $this->pickImageModel($imageDirectory['models'], (string) $data['model']);
                    if ($pickedImage === null) {
                        if ($createdTempProfile) {
                            $probeProfile->delete();
                        }
                        $skipped['image'] = '当前 Magpie 目录中未发现可用的文生图模型，请按需在下方配置第三方生图模型。';
                    } else {
                        $imagePayload = [
                            'slot' => 'image',
                            'target_alias' => $data['target_alias'],
                            'model' => MagpieGateway::IMAGE_AUTO_MODEL,
                            'enabled' => true,
                        ];
                        if ($sharedCredential !== null) {
                            $imagePayload['api_key'] = $sharedCredential;
                        }
                        $imageProfile = $probeProfile->model === MagpieGateway::IMAGE_AUTO_MODEL && $sharedCredential === null
                            ? $probeProfile
                            : $this->save($imagePayload, $probeProfile->id);
                        $this->bind('image', [
                            'source_type' => 'profile',
                            'profile_id' => $imageProfile->id,
                            'revision' => $imageProfile->revision,
                        ]);
                        $applied[] = 'image';
                    }
                } catch (MagpieException $e) {
                    if ($createdTempProfile) {
                        $probeProfile->delete();
                    }
                    $skipped['image'] = $e->getMessage();
                }
            }
        }

        if (in_array('embedding', $syncSlots, true)) {
            if (! $overwriteDirect && $this->hasActiveDirectBinding('embedding', $tenantId)) {
                $skipped['embedding'] = '保留现有第三方直连向量模型。';
            } elseif (! $overwriteDirect && $this->selection('embedding', $tenantId)?->source_type === 'disabled') {
                $skipped['embedding'] = '保留已停用的向量模型设置。';
            } elseif (KnowledgeDocument::withoutGlobalScopes()->where('tenant_id', $tenantId)->exists()) {
                $skipped['embedding'] = '工作区已有知识库材料，如需更换向量模型请在下方走索引重建流程。';
            } else {
                $existingEmbedding = ModelConnectionProfile::query()->where('tenant_id', $tenantId)->where('slot', 'embedding')->first();
                $probeProfile = $existingEmbedding;
                $createdTempProfile = false;
                if ($probeProfile === null || $probeProfile->target_alias !== $data['target_alias'] || ! $probeProfile->enabled) {
                    $probePayload = [
                        'slot' => 'embedding',
                        'target_alias' => $data['target_alias'],
                        'model' => $existingEmbedding?->model,
                        'enabled' => true,
                    ];
                    if ($sharedCredential !== null) {
                        $probePayload['api_key'] = $sharedCredential;
                    }
                    $probeProfile = $this->save($probePayload, $existingEmbedding?->id);
                    $createdTempProfile = $existingEmbedding === null;
                }
                try {
                    $embeddingDirectory = $this->gateway->directory($probeProfile, refresh: true);
                    $pickedEmbedding = $this->pickEmbeddingModel($embeddingDirectory['models']);
                    if ($pickedEmbedding === null) {
                        if ($createdTempProfile) {
                            $probeProfile->delete();
                        }
                        $skipped['embedding'] = '当前 Magpie 未提供向量模型，知识库向量请在下方「第三方 API 直连」填写任意厂商的 1024 维 Key。';
                    } else {
                        $embeddingPayload = [
                            'slot' => 'embedding',
                            'target_alias' => $data['target_alias'],
                            'model' => $pickedEmbedding,
                            'enabled' => true,
                        ];
                        if ($sharedCredential !== null) {
                            $embeddingPayload['api_key'] = $sharedCredential;
                        }
                        $embeddingProfile = $this->save($embeddingPayload, $probeProfile->id);
                        if ($this->isKnown1024EmbeddingModel($pickedEmbedding)) {
                            $proof = $this->recordMagpieEmbeddingVerification($tenantId, $embeddingProfile);
                            $this->bind('embedding', [
                                'source_type' => 'profile',
                                'profile_id' => $embeddingProfile->id,
                                'revision' => $embeddingProfile->revision,
                                'verification_token' => $proof,
                            ]);
                            $applied[] = 'embedding';
                        } else {
                            $skipped['embedding'] = "已在 Magpie 自动发现向量模型 {$pickedEmbedding}，请展开向量模型点击「测试 1024 维连接」确认维度后启用。";
                        }
                    }
                } catch (MagpieException $e) {
                    if ($createdTempProfile) {
                        $probeProfile->delete();
                    }
                    $skipped['embedding'] = $e->reason === 'empty_embedding_catalog'
                        ? '当前 Magpie 未提供向量模型，知识库向量请在下方「第三方 API 直连」填写任意厂商的 1024 维 Key。'
                        : $e->getMessage();
                }
            }
        }

        $slotLabels = ['text' => '文本', 'vision' => '识图', 'image' => '生图', 'embedding' => '向量'];
        $enabledNames = array_map(static fn (string $s): string => $slotLabels[$s] ?? $s, $applied);

        return $this->listing() + [
            'applied' => $applied,
            'skipped' => $skipped,
            'message' => '已启用 Magpie 作为'.implode('、', $enabledNames).'模型。',
        ];
    }

    public function profileEmbeddingFingerprint(int $tenantId, ModelConnectionProfile $profile): string
    {
        return hash_hmac('sha256', json_encode([
            $tenantId, 'magpie', $profile->id, $profile->revision, $profile->target_alias, $profile->model,
        ]), (string) config('app.key'));
    }

    public function recordMagpieEmbeddingVerification(int $tenantId, ModelConnectionProfile $profile): string
    {
        $token = 'magpie-emb-'.bin2hex(random_bytes(24));
        Cache::put('magpie-embedding-proof:'.$token, $this->profileEmbeddingFingerprint($tenantId, $profile), now()->addMinutes(15));

        return $token;
    }

    private function assertMagpieEmbeddingProof(int $tenantId, ModelConnectionProfile $profile, ?string $token): void
    {
        $expected = $this->profileEmbeddingFingerprint($tenantId, $profile);
        $proof = $token !== null && $token !== '' ? Cache::get('magpie-embedding-proof:'.$token) : null;
        if (! is_string($proof) || ! hash_equals($expected, $proof)) {
            throw ValidationException::withMessages([
                'model' => '知识库只接受 1024 维向量。请先点击“测试连接”确认该 Magpie 向量模型返回 1024 维向量后再启用。',
            ]);
        }
    }

    private function hasActiveDirectBinding(string $slot, int $tenantId): bool
    {
        $binding = $this->selection($slot, $tenantId);
        if ($binding !== null && $binding->source_type !== 'legacy') {
            return false;
        }

        return TenantAiKey::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('slot', $slot)
            ->where('is_active', true)
            ->exists();
    }

    /**
     * @param  list<array<string, mixed>>  $models
     */
    private function pickVisionModel(array $models, string $preferredModel): ?string
    {
        $owner = str_contains($preferredModel, '/') ? substr($preferredModel, 0, strpos($preferredModel, '/')) : null;
        $sameOwner = null;
        $anyVision = null;
        foreach ($models as $entry) {
            if (($entry['image_input'] ?? null) !== true) {
                continue;
            }
            $id = (string) ($entry['id'] ?? '');
            if ($id === $preferredModel) {
                return $id;
            }
            if ($owner !== null && $sameOwner === null && str_starts_with($id, $owner.'/')) {
                $sameOwner = $id;
            }
            if ($anyVision === null) {
                $anyVision = $id;
            }
        }

        return $sameOwner ?? $anyVision;
    }

    /**
     * 从 Magpie 生图目录挑选具体可用模型（跳过合成的 auto 占位项，优先同上游前缀与 pro/max 版本）。
     *
     * @param  list<array<string, mixed>>  $models
     */
    private function pickImageModel(array $models, string $preferredTextModel): ?string
    {
        $preferredOwner = str_contains($preferredTextModel, '/')
            ? substr($preferredTextModel, 0, strpos($preferredTextModel, '/'))
            : null;
        $sameOwner = null;
        $anyConcrete = null;

        foreach ($models as $entry) {
            $id = (string) ($entry['id'] ?? '');
            if ($id === '' || $id === MagpieGateway::IMAGE_AUTO_MODEL || ($entry['auto'] ?? false) === true) {
                continue;
            }
            if ($anyConcrete === null) {
                $anyConcrete = $id;
            }
            if ($preferredOwner !== null && $sameOwner === null) {
                $owner = is_string($entry['owned_by'] ?? null) && $entry['owned_by'] !== ''
                    ? $entry['owned_by']
                    : (str_contains($id, '/') ? substr($id, 0, strpos($id, '/')) : null);
                if ($owner === $preferredOwner) {
                    $sameOwner = $id;
                }
            }
        }

        return $sameOwner ?? $anyConcrete;
    }

    /**
     * @param  list<array<string, mixed>>  $models
     */
    private function pickEmbeddingModel(array $models): ?string
    {
        $first = null;
        foreach ($models as $entry) {
            $id = (string) ($entry['id'] ?? '');
            if ($id === '') {
                continue;
            }
            if ($first === null) {
                $first = $id;
            }
            if ($this->isKnown1024EmbeddingModel($id)) {
                return $id;
            }
        }

        return $first;
    }

    private function isKnown1024EmbeddingModel(string $modelId): bool
    {
        $lower = strtolower(trim($modelId));
        $bare = str_contains($lower, '/') ? substr($lower, strrpos($lower, '/') + 1) : $lower;

        return in_array($bare, self::KNOWN_1024_EMBEDDING_MODELS, true);
    }

    public function delete(int $id): ModelConnectionProfile
    {
        $tenantId = $this->workspace();

        return DB::transaction(function () use ($tenantId, $id): ModelConnectionProfile {
            $this->lockWorkspace($tenantId);
            $profile = $this->requireProfile($id);
            $binding = $this->selection($profile->slot, $tenantId);
            abort_if($binding?->source_type === 'profile' && (int) $binding->profile_id === $id, 409,
                '请先切换当前来源，再删除 Magpie 配置。');
            $profile->delete();

            return $profile;
        });
    }

    public function requireProfile(int $id): ModelConnectionProfile
    {
        $profile = $this->profile($id, $this->workspace());
        abort_if($profile === null, 404);

        return $profile;
    }

    public function publicProfile(ModelConnectionProfile $profile): array
    {
        $key = $profile->credential;
        $public = $profile->only([
            'id', 'slot', 'provider', 'label', 'target_alias', 'base_url', 'model', 'auth_mode', 'revision', 'enabled',
        ]);
        $public['target_revision'] = $profile->target_revision;
        $public['key_preview'] = match (true) {
            $key === null => null,
            strlen($key) > 8 => substr($key, 0, 4).'••••'.substr($key, -4),
            default => '••••',
        };

        return $public;
    }

    public function publicBinding(?ModelSlotBinding $binding): array
    {
        return ['source_type' => $binding?->source_type ?? 'legacy', 'profile_id' => $binding?->profile_id];
    }

    private function workspace(): int
    {
        abort_unless(TenantContext::has(), 403);

        return TenantContext::id();
    }

    private function lockWorkspace(int $tenantId): void
    {
        Tenant::query()->lockForUpdate()->findOrFail($tenantId);
    }

    private function checkRevision(ModelConnectionProfile $profile, int|string|null $revision): void
    {
        abort_if($revision !== null && (int) $revision !== $profile->revision, 409, 'Magpie 配置已更新，请刷新后重试。');
    }
}
