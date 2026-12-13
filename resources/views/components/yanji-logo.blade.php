@props(['variant' => 'compact', 'label' => null])
@php
    $branding = app(\App\Services\Branding\BrandingService::class)->instanceBranding();
    $effectiveLabel = is_string($label) && trim($label) !== '' ? trim($label) : $branding['effective_brand_name'];
    $assets = [
        'compact' => ['yanji-compact.svg', 518, 180],
        'horizontal' => ['yanji-horizontal.svg', 704, 260],
        'symbol' => ['yanji-symbol.svg', 256, 260],
    ];
    [$filename, $width, $height] = $assets[$variant] ?? $assets['compact'];
    $defaultSrc = '/brand/yanji/v1/'.$filename;
    $useCustom = $branding['has_custom_logo'] && is_string($branding['logo_url']) && $branding['logo_url'] !== '';
    $src = $useCustom ? $branding['logo_url'] : $defaultSrc;
    $imgAttrs = [
        'src' => $src,
        'alt' => $effectiveLabel,
        'decoding' => 'async',
        'data-brand-logo' => 'true',
        'data-brand-variant' => $variant,
        'data-brand-default-src' => $defaultSrc,
    ];
    if (! $useCustom) {
        $imgAttrs['width'] = $width;
        $imgAttrs['height'] = $height;
    }
@endphp
<img {{ $attributes->class(['yanji-logo', 'yanji-logo--custom' => $useCustom])->merge($imgAttrs) }}>
