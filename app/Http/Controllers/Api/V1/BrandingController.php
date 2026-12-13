<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Branding\BrandingService;
use App\Support\Permissions;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class BrandingController extends Controller
{
    public function __construct(private readonly BrandingService $branding) {}

    /**
     * GET /api/v1/branding
     */
    public function show(Request $request): JsonResponse
    {
        $tenantId = TenantContext::id();
        $role = (string) ($request->user()?->role ?? '');

        return response()->json([
            'data' => $this->branding->workspacePayload(
                tenantId: $tenantId,
                canManageWorkspace: Permissions::allows($role, 'settings:update'),
                canManageInstance: Permissions::allows($role, 'platform:operations'),
            ),
        ]);
    }

    /**
     * GET /api/v1/branding/workspace/logo
     * Strictly scoped to the authenticated user's current tenant context.
     */
    public function workspaceLogo(): Response
    {
        $tenantId = TenantContext::id();
        $logo = $this->branding->readWorkspaceLogo($tenantId);
        if ($logo === null) {
            abort(404);
        }

        return response($logo['bytes'], 200, [
            'Content-Type' => $logo['mime'],
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * POST /api/v1/branding/workspace
     */
    public function updateWorkspace(Request $request): JsonResponse
    {
        $tenantId = TenantContext::id();
        $role = (string) ($request->user()?->role ?? '');

        $input = $this->extractBrandingInput($request);
        $this->branding->updateWorkspaceBranding(
            tenantId: $tenantId,
            hasBrandNameInput: $input['has_brand_name'],
            brandName: $input['brand_name'],
            logoFile: $input['logo'],
            clearLogo: $input['clear_logo'],
            clearBrandName: $input['clear_brand_name'],
        );

        return response()->json([
            'data' => $this->branding->workspacePayload(
                tenantId: $tenantId,
                canManageWorkspace: Permissions::allows($role, 'settings:update'),
                canManageInstance: Permissions::allows($role, 'platform:operations'),
            ),
            'message' => '工作区品牌标识已保存。',
        ]);
    }

    /**
     * DELETE /api/v1/branding/workspace
     */
    public function resetWorkspace(Request $request): JsonResponse
    {
        $tenantId = TenantContext::id();
        $role = (string) ($request->user()?->role ?? '');
        $this->branding->resetWorkspaceBranding($tenantId);

        return response()->json([
            'data' => $this->branding->workspacePayload(
                tenantId: $tenantId,
                canManageWorkspace: Permissions::allows($role, 'settings:update'),
                canManageInstance: Permissions::allows($role, 'platform:operations'),
            ),
            'message' => '工作区品牌标识已恢复默认。',
        ]);
    }

    /**
     * POST /api/v1/platform/branding
     */
    public function updateInstance(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = (int) ($user?->tenant_id ?? 0);
        $role = (string) ($user?->role ?? '');

        $input = $this->extractBrandingInput($request);
        $this->branding->updateInstanceBranding(
            hasBrandNameInput: $input['has_brand_name'],
            brandName: $input['brand_name'],
            logoFile: $input['logo'],
            clearLogo: $input['clear_logo'],
            clearBrandName: $input['clear_brand_name'],
        );

        return response()->json([
            'data' => $this->branding->workspacePayload(
                tenantId: $tenantId,
                canManageWorkspace: Permissions::allows($role, 'settings:update'),
                canManageInstance: Permissions::allows($role, 'platform:operations'),
            ),
            'message' => '实例品牌标识已保存，登录页与工作台均已更新。',
        ]);
    }

    /**
     * DELETE /api/v1/platform/branding
     */
    public function resetInstance(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = (int) ($user?->tenant_id ?? 0);
        $role = (string) ($user?->role ?? '');
        $this->branding->resetInstanceBranding();

        return response()->json([
            'data' => $this->branding->workspacePayload(
                tenantId: $tenantId,
                canManageWorkspace: Permissions::allows($role, 'settings:update'),
                canManageInstance: Permissions::allows($role, 'platform:operations'),
            ),
            'message' => '实例品牌标识已恢复默认。',
        ]);
    }

    /**
     * @return array{
     *     has_brand_name: bool,
     *     brand_name: ?string,
     *     logo: ?\Illuminate\Http\UploadedFile,
     *     clear_logo: bool,
     *     clear_brand_name: bool
     * }
     */
    private function extractBrandingInput(Request $request): array
    {
        $request->validate([
            'brand_name' => ['nullable', 'string', 'max:'.BrandingService::MAX_BRAND_NAME_LENGTH],
            'logo' => ['nullable', 'file', 'max:'.(int) ceil(BrandingService::MAX_LOGO_BYTES / 1024)],
        ], [
            'brand_name.max' => '品牌名称不能超过 '.BrandingService::MAX_BRAND_NAME_LENGTH.' 个字。',
            'logo.file' => '请选择有效的图片文件。',
            'logo.max' => 'Logo 图片不能超过 2 MB。',
        ]);

        $hasBrandName = $request->exists('brand_name');
        $brandName = $hasBrandName ? $request->input('brand_name') : null;
        $logo = $request->file('logo');
        $clearLogo = $this->parseBool($request->input('clear_logo'));
        $clearBrandName = $this->parseBool($request->input('clear_brand_name'));

        if (! $hasBrandName && $logo === null && ! $clearLogo && ! $clearBrandName) {
            throw ValidationException::withMessages([
                'logo' => ['请上传 Logo 图片或填写品牌名称。'],
            ]);
        }

        return [
            'has_brand_name' => $hasBrandName,
            'brand_name' => is_string($brandName) ? $brandName : null,
            'logo' => $logo instanceof \Illuminate\Http\UploadedFile ? $logo : null,
            'clear_logo' => $clearLogo,
            'clear_brand_name' => $clearBrandName,
        ];
    }

    private function parseBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value === 1;
        }
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
        }

        return false;
    }
}
