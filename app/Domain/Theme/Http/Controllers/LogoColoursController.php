<?php

declare(strict_types=1);

namespace App\Domain\Theme\Http\Controllers;

use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\Support\TenantContext;
use App\Domain\Theme\Models\StoreMedia;
use App\Domain\Theme\Policies\ThemePolicy;
use App\Domain\Theme\Services\BrandPaletteAdvisor;
use App\Domain\Theme\Services\LogoColours;
use App\Domain\Theme\Services\StoreMediaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Phase B59 — POST /api/v1/store/theme/logo-colours: "Get theme and brand
 * colours". Reads the colours of a logo this store uploaded, and answers the
 * theme that suits them and three full colour sets for the storefront.
 * Nothing is saved; the screen puts the choice into the draft.
 *
 * Only the store's own uploads are read (from its disk, never fetched from
 * an address), so no other site is contacted and no other store's file is
 * opened (Module 17 §7).
 */
final class LogoColoursController
{
    public function __invoke(Request $request, StoreMediaService $media, LogoColours $logo, BrandPaletteAdvisor $advisor): JsonResponse
    {
        abort_unless(app(ThemePolicy::class)->manage($request->user()), 403);
        $data = $request->validate(['logo_url' => ['required', 'string', 'max:2048']]);

        $store = Store::query()->findOrFail(app(TenantContext::class)->storeId());
        $path = (string) (parse_url($data['logo_url'], PHP_URL_PATH) ?? '');
        if (! $media->ownsPath($store, $path)) {
            return response()->json([
                'message' => 'Upload the logo here first: colours are read only from a logo uploaded to your store.',
                'code' => 'logo_not_uploaded',
            ], 422);
        }

        $item = StoreMedia::query()->where('path', substr($path, strlen('/storage/')))->firstOrFail();
        $bytes = Storage::disk($item->disk)->get($item->path);
        if ($bytes === null) {
            return response()->json(['message' => 'The logo file is missing. Upload it again.', 'code' => 'logo_missing'], 422);
        }

        $found = $logo->extract($bytes);

        return response()->json(['data' => [
            'colours' => $found['colours'],
            'background' => $found['background'],
            ...$advisor->advise($found['colours']),
        ]]);
    }
}
