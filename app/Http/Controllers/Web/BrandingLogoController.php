<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\Branding\BrandingService;
use Illuminate\Http\Response;

class BrandingLogoController extends Controller
{
    public function __construct(private readonly BrandingService $branding) {}

    /**
     * GET /brand/custom/instance-logo
     * Publicly serves ONLY the instance-level custom PNG/WebP/JPG logo (never tenant-private files).
     */
    public function instanceLogo(): Response
    {
        $logo = $this->branding->readInstanceLogo();
        if ($logo === null) {
            abort(404);
        }

        return response($logo['bytes'], 200, [
            'Content-Type' => $logo['mime'],
            'Cache-Control' => 'public, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
