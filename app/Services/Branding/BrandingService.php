<?php

namespace App\Services\Branding;

use App\Models\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class BrandingService
{
    public const MAX_LOGO_BYTES = 2 * 1024 * 1024;

    public const MAX_BRAND_NAME_LENGTH = 40;

    public const MAX_DIMENSION = 4096;

    public const MIN_DIMENSION = 8;

    /** @var array<string, string> */
    public const ALLOWED_MIMES = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
    ];

    private const INSTANCE_LOGO_PREFIX = 'branding/instance/';

    private const WORKSPACE_LOGO_ROOT = 'branding/tenants/';

    private const INSTANCE_LOGO_ROUTE = '/brand/custom/instance-logo';

    private const WORKSPACE_LOGO_ROUTE = '/api/v1/branding/workspace/logo';

    public function defaultBrandName(): string
    {
        return (string) config('brand.name', '言及');
    }

    /**
     * Public/SSR-safe instance branding summary (never reads tenant-private branding).
     *
     * @return array{
     *     brand_name: ?string,
     *     effective_brand_name: string,
     *     has_custom_logo: bool,
     *     logo_url: ?string,
     *     logo_version: ?string,
     *     logo_mime: ?string
     * }
     */
    public function instanceBranding(): array
    {
        $row = $this->readInstanceRow();
        $customName = $this->cleanStoredName($row?->brand_name ?? null);
        $path = is_string($row?->brand_logo_path ?? null) ? $row->brand_logo_path : null;
        $mime = is_string($row?->brand_logo_mime ?? null) ? $row->brand_logo_mime : null;
        $version = is_string($row?->brand_logo_version ?? null) ? $row->brand_logo_version : null;

        $hasLogo = $path !== null
            && $this->isSafeRelativePath($path, self::INSTANCE_LOGO_PREFIX)
            && $mime !== null
            && isset(self::ALLOWED_MIMES[$mime])
            && Storage::disk('local')->exists($path);

        return [
            'brand_name' => $customName,
            'effective_brand_name' => $customName ?? $this->defaultBrandName(),
            'has_custom_logo' => $hasLogo,
            'logo_url' => $hasLogo ? self::INSTANCE_LOGO_ROUTE.'?v='.rawurlencode($version ?: '1') : null,
            'logo_version' => $hasLogo ? ($version ?: '1') : null,
            'logo_mime' => $hasLogo ? $mime : null,
        ];
    }

    /**
     * Full branding payload for an authenticated workspace (tenant-isolated).
     *
     * @return array<string, mixed>
     */
    public function workspacePayload(int $tenantId, bool $canManageWorkspace, bool $canManageInstance): array
    {
        $instance = $this->instanceBranding();
        $workspace = $this->workspaceBranding($tenantId);
        $defaultName = $this->defaultBrandName();

        $effectiveName = $workspace['brand_name'] ?? $instance['brand_name'] ?? $defaultName;

        if ($workspace['has_custom_logo']) {
            $logoSource = 'workspace';
            $logoUrl = $workspace['logo_url'];
            $logoVersion = $workspace['logo_version'];
        } elseif ($instance['has_custom_logo']) {
            $logoSource = 'instance';
            $logoUrl = $instance['logo_url'];
            $logoVersion = $instance['logo_version'];
        } else {
            $logoSource = 'default';
            $logoUrl = '/brand/yanji/v1/yanji-compact.svg';
            $logoVersion = null;
        }

        return [
            'workspace' => $workspace,
            'instance' => [
                'brand_name' => $instance['brand_name'],
                'has_custom_logo' => $instance['has_custom_logo'],
                'logo_url' => $instance['logo_url'],
                'logo_version' => $instance['logo_version'],
                'logo_mime' => $instance['logo_mime'],
            ],
            'effective' => [
                'brand_name' => $effectiveName,
                'logo_source' => $logoSource,
                'logo_url' => $logoUrl,
                'logo_version' => $logoVersion,
            ],
            'defaults' => [
                'brand_name' => $defaultName,
                'compact_logo_url' => '/brand/yanji/v1/yanji-compact.svg',
                'horizontal_logo_url' => '/brand/yanji/v1/yanji-horizontal.svg',
                'symbol_logo_url' => '/brand/yanji/v1/yanji-symbol.svg',
            ],
            'permissions' => [
                'can_manage_workspace' => $canManageWorkspace,
                'can_manage_instance' => $canManageInstance,
            ],
            'limits' => [
                'max_logo_bytes' => self::MAX_LOGO_BYTES,
                'max_brand_name_length' => self::MAX_BRAND_NAME_LENGTH,
                'allowed_mimes' => array_keys(self::ALLOWED_MIMES),
            ],
        ];
    }

    /**
     * @return array{
     *     brand_name: ?string,
     *     has_custom_logo: bool,
     *     logo_url: ?string,
     *     logo_version: ?string,
     *     logo_mime: ?string
     * }
     */
    public function workspaceBranding(int $tenantId): array
    {
        $row = $this->readTenantRow($tenantId);
        $customName = $this->cleanStoredName($row?->brand_name ?? null);
        $path = is_string($row?->brand_logo_path ?? null) ? $row->brand_logo_path : null;
        $mime = is_string($row?->brand_logo_mime ?? null) ? $row->brand_logo_mime : null;
        $version = is_string($row?->brand_logo_version ?? null) ? $row->brand_logo_version : null;

        $prefix = $this->workspacePrefix($tenantId);
        $hasLogo = $path !== null
            && $this->isSafeRelativePath($path, $prefix)
            && $mime !== null
            && isset(self::ALLOWED_MIMES[$mime])
            && Storage::disk('local')->exists($path);

        return [
            'brand_name' => $customName,
            'has_custom_logo' => $hasLogo,
            'logo_url' => $hasLogo ? self::WORKSPACE_LOGO_ROUTE.'?v='.rawurlencode($version ?: '1') : null,
            'logo_version' => $hasLogo ? ($version ?: '1') : null,
            'logo_mime' => $hasLogo ? $mime : null,
        ];
    }

    /**
     * Update workspace-level custom branding (strictly scoped to $tenantId).
     */
    public function updateWorkspaceBranding(
        int $tenantId,
        bool $hasBrandNameInput,
        ?string $brandName,
        ?UploadedFile $logoFile,
        bool $clearLogo = false,
        bool $clearBrandName = false,
    ): void {
        $normalizedName = $hasBrandNameInput ? $this->normalizeBrandName($brandName) : null;
        $decoded = $logoFile !== null ? $this->validateUploadedLogo($logoFile) : null;

        $newPath = null;
        $newVersion = null;
        if ($decoded !== null) {
            $newVersion = $this->generateVersion($decoded['bytes']);
            $newPath = $this->workspacePrefix($tenantId).'logo-'.$newVersion.'.'.$decoded['ext'];
            Storage::disk('local')->put($newPath, $decoded['bytes']);
        }

        $oldPathToDelete = null;
        try {
            DB::transaction(function () use (
                $tenantId,
                $hasBrandNameInput,
                $normalizedName,
                $clearBrandName,
                $clearLogo,
                $decoded,
                $newPath,
                $newVersion,
                &$oldPathToDelete,
            ): void {
                $tenant = Tenant::query()->whereKey($tenantId)->lockForUpdate()->firstOrFail();
                $previousPath = is_string($tenant->brand_logo_path) ? $tenant->brand_logo_path : null;

                $updates = [];
                if ($clearBrandName) {
                    $updates['brand_name'] = null;
                } elseif ($hasBrandNameInput) {
                    $updates['brand_name'] = $normalizedName;
                }

                if ($decoded !== null && $newPath !== null && $newVersion !== null) {
                    $updates['brand_logo_path'] = $newPath;
                    $updates['brand_logo_mime'] = $decoded['mime'];
                    $updates['brand_logo_version'] = $newVersion;
                    if ($previousPath !== null && $previousPath !== $newPath) {
                        $oldPathToDelete = $previousPath;
                    }
                } elseif ($clearLogo) {
                    $updates['brand_logo_path'] = null;
                    $updates['brand_logo_mime'] = null;
                    $updates['brand_logo_version'] = null;
                    if ($previousPath !== null) {
                        $oldPathToDelete = $previousPath;
                    }
                }

                if ($updates !== []) {
                    $tenant->forceFill($updates)->save();
                }
            });
        } catch (\Throwable $error) {
            if ($newPath !== null) {
                Storage::disk('local')->delete($newPath);
            }
            throw $error;
        }

        if ($oldPathToDelete !== null && $this->isSafeRelativePath($oldPathToDelete, $this->workspacePrefix($tenantId))) {
            Storage::disk('local')->delete($oldPathToDelete);
        }
    }

    public function resetWorkspaceBranding(int $tenantId): void
    {
        $this->updateWorkspaceBranding(
            tenantId: $tenantId,
            hasBrandNameInput: false,
            brandName: null,
            logoFile: null,
            clearLogo: true,
            clearBrandName: true,
        );
    }

    /**
     * Update instance-level custom branding (login page, local-start, and default fallback).
     */
    public function updateInstanceBranding(
        bool $hasBrandNameInput,
        ?string $brandName,
        ?UploadedFile $logoFile,
        bool $clearLogo = false,
        bool $clearBrandName = false,
    ): void {
        $normalizedName = $hasBrandNameInput ? $this->normalizeBrandName($brandName) : null;
        $decoded = $logoFile !== null ? $this->validateUploadedLogo($logoFile) : null;

        $newPath = null;
        $newVersion = null;
        if ($decoded !== null) {
            $newVersion = $this->generateVersion($decoded['bytes']);
            $newPath = self::INSTANCE_LOGO_PREFIX.'logo-'.$newVersion.'.'.$decoded['ext'];
            Storage::disk('local')->put($newPath, $decoded['bytes']);
        }

        $oldPathToDelete = null;
        try {
            DB::transaction(function () use (
                $hasBrandNameInput,
                $normalizedName,
                $clearBrandName,
                $clearLogo,
                $decoded,
                $newPath,
                $newVersion,
                &$oldPathToDelete,
            ): void {
                $row = DB::table('instance_settings')->where('id', 1)->lockForUpdate()->first();
                if ($row === null) {
                    DB::table('instance_settings')->insert(['id' => 1, 'registration_enabled' => false]);
                    $row = DB::table('instance_settings')->where('id', 1)->lockForUpdate()->first();
                }
                $previousPath = is_string($row?->brand_logo_path ?? null) ? $row->brand_logo_path : null;

                $updates = [];
                if ($clearBrandName) {
                    $updates['brand_name'] = null;
                } elseif ($hasBrandNameInput) {
                    $updates['brand_name'] = $normalizedName;
                }

                if ($decoded !== null && $newPath !== null && $newVersion !== null) {
                    $updates['brand_logo_path'] = $newPath;
                    $updates['brand_logo_mime'] = $decoded['mime'];
                    $updates['brand_logo_version'] = $newVersion;
                    if ($previousPath !== null && $previousPath !== $newPath) {
                        $oldPathToDelete = $previousPath;
                    }
                } elseif ($clearLogo) {
                    $updates['brand_logo_path'] = null;
                    $updates['brand_logo_mime'] = null;
                    $updates['brand_logo_version'] = null;
                    if ($previousPath !== null) {
                        $oldPathToDelete = $previousPath;
                    }
                }

                if ($updates !== []) {
                    DB::table('instance_settings')->where('id', 1)->update($updates);
                }
            });
        } catch (\Throwable $error) {
            if ($newPath !== null) {
                Storage::disk('local')->delete($newPath);
            }
            throw $error;
        }

        if ($oldPathToDelete !== null && $this->isSafeRelativePath($oldPathToDelete, self::INSTANCE_LOGO_PREFIX)) {
            Storage::disk('local')->delete($oldPathToDelete);
        }
    }

    public function resetInstanceBranding(): void
    {
        $this->updateInstanceBranding(
            hasBrandNameInput: false,
            brandName: null,
            logoFile: null,
            clearLogo: true,
            clearBrandName: true,
        );
    }

    /**
     * @return array{bytes: string, mime: string, version: string}|null
     */
    public function readInstanceLogo(): ?array
    {
        $row = $this->readInstanceRow();
        $path = is_string($row?->brand_logo_path ?? null) ? $row->brand_logo_path : null;
        $version = is_string($row?->brand_logo_version ?? null) ? $row->brand_logo_version : '1';

        return $this->readValidatedLogoFile($path, self::INSTANCE_LOGO_PREFIX, $version);
    }

    /**
     * @return array{bytes: string, mime: string, version: string}|null
     */
    public function readWorkspaceLogo(int $tenantId): ?array
    {
        $row = $this->readTenantRow($tenantId);
        $path = is_string($row?->brand_logo_path ?? null) ? $row->brand_logo_path : null;
        $version = is_string($row?->brand_logo_version ?? null) ? $row->brand_logo_version : '1';

        return $this->readValidatedLogoFile($path, $this->workspacePrefix($tenantId), $version);
    }

    /**
     * Strictly validate uploaded logo binary (PNG / JPEG / WebP only; rejects SVG, HTML, polyglots).
     *
     * @return array{bytes: string, mime: string, ext: string, width: int, height: int}
     */
    public function validateUploadedLogo(UploadedFile $file): array
    {
        if (! $file->isValid()) {
            throw ValidationException::withMessages([
                'logo' => ['Logo 图片上传未完成，请重新选择文件后再试。'],
            ]);
        }

        $size = $file->getSize();
        if (! is_int($size) || $size <= 0) {
            throw ValidationException::withMessages([
                'logo' => ['上传的 Logo 图片为空，请重新选择。'],
            ]);
        }
        if ($size > self::MAX_LOGO_BYTES) {
            throw ValidationException::withMessages([
                'logo' => ['Logo 图片不能超过 2 MB。'],
            ]);
        }

        $bytes = @file_get_contents($file->getRealPath());
        if (! is_string($bytes) || $bytes === '') {
            throw ValidationException::withMessages([
                'logo' => ['无法读取上传的 Logo 文件。'],
            ]);
        }
        if (strlen($bytes) > self::MAX_LOGO_BYTES) {
            throw ValidationException::withMessages([
                'logo' => ['Logo 图片不能超过 2 MB。'],
            ]);
        }

        $detectedMime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (! is_string($detectedMime) || ! isset(self::ALLOWED_MIMES[$detectedMime])) {
            throw ValidationException::withMessages([
                'logo' => ['仅支持 PNG、WebP 或 JPG 图片，不支持 SVG 或其他文件格式。'],
            ]);
        }

        $imageInfo = @getimagesizefromstring($bytes);
        if (! is_array($imageInfo) || count($imageInfo) < 3) {
            throw ValidationException::withMessages([
                'logo' => ['图片文件内容无效或已损坏，请换一张 PNG、WebP 或 JPG 图片。'],
            ]);
        }

        $width = (int) ($imageInfo[0] ?? 0);
        $height = (int) ($imageInfo[1] ?? 0);
        $infoMime = image_type_to_mime_type((int) ($imageInfo[2] ?? 0));

        if ($infoMime !== $detectedMime) {
            throw ValidationException::withMessages([
                'logo' => ['图片文件头与实际格式不一致，仅支持标准 PNG、WebP 或 JPG 图片。'],
            ]);
        }
        if ($width < self::MIN_DIMENSION || $height < self::MIN_DIMENSION || $width > self::MAX_DIMENSION || $height > self::MAX_DIMENSION) {
            throw ValidationException::withMessages([
                'logo' => ['Logo 图片尺寸需在 8×8 至 4096×4096 像素之间。'],
            ]);
        }

        return [
            'bytes' => $bytes,
            'mime' => $detectedMime,
            'ext' => self::ALLOWED_MIMES[$detectedMime],
            'width' => $width,
            'height' => $height,
        ];
    }

    private function normalizeBrandName(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $clean = preg_replace('/[\x00-\x1F\x7F]+/u', '', trim($raw));
        $clean = is_string($clean) ? trim($clean) : '';
        if ($clean === '') {
            return null;
        }
        if (mb_strlen($clean, 'UTF-8') > self::MAX_BRAND_NAME_LENGTH) {
            throw ValidationException::withMessages([
                'brand_name' => ['品牌名称不能超过 '.self::MAX_BRAND_NAME_LENGTH.' 个字。'],
            ]);
        }

        return $clean;
    }

    private function cleanStoredName(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $clean = trim($value);

        return $clean === '' ? null : $clean;
    }

    private function workspacePrefix(int $tenantId): string
    {
        return self::WORKSPACE_LOGO_ROOT.'tenant-'.$tenantId.'/';
    }

    private function isSafeRelativePath(string $path, string $expectedPrefix): bool
    {
        return str_starts_with($path, $expectedPrefix)
            && ! str_contains($path, '..')
            && ! str_contains($path, '\\')
            && preg_match('/\A[a-zA-Z0-9\/._-]+\z/', $path) === 1;
    }

    /**
     * @return array{bytes: string, mime: string, version: string}|null
     */
    private function readValidatedLogoFile(?string $path, string $expectedPrefix, string $version): ?array
    {
        if ($path === null || ! $this->isSafeRelativePath($path, $expectedPrefix)) {
            return null;
        }
        if (! Storage::disk('local')->exists($path)) {
            return null;
        }
        $bytes = Storage::disk('local')->get($path);
        if (! is_string($bytes) || $bytes === '') {
            return null;
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (! is_string($mime) || ! isset(self::ALLOWED_MIMES[$mime])) {
            return null;
        }

        return [
            'bytes' => $bytes,
            'mime' => $mime,
            'version' => $version,
        ];
    }

    private function readInstanceRow(): ?object
    {
        try {
            if (! Schema::hasTable('instance_settings') || ! Schema::hasColumn('instance_settings', 'brand_name')) {
                return null;
            }

            return DB::table('instance_settings')
                ->where('id', 1)
                ->first(['brand_name', 'brand_logo_path', 'brand_logo_mime', 'brand_logo_version']);
        } catch (\Throwable) {
            return null;
        }
    }

    private function readTenantRow(int $tenantId): ?object
    {
        try {
            if (! Schema::hasTable('tenants') || ! Schema::hasColumn('tenants', 'brand_name')) {
                return null;
            }

            return DB::table('tenants')
                ->where('id', $tenantId)
                ->first(['brand_name', 'brand_logo_path', 'brand_logo_mime', 'brand_logo_version']);
        } catch (\Throwable) {
            return null;
        }
    }

    private function generateVersion(string $bytes): string
    {
        return substr(hash('sha256', $bytes.Str::random(16)), 0, 16);
    }
}
