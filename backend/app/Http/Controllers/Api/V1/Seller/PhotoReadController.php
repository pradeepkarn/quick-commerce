<?php

namespace App\Http\Controllers\Api\V1\Seller;

use App\Catalog\Models\PackRead;
use App\Catalog\PhotoRead\PackReadFailed;
use App\Catalog\PhotoRead\PackReadService;
use App\Catalog\Services\SellerCatalogService;
use App\Http\Requests\Api\V1\SellerReadPhotosRequest;
use App\Models\SellerProfile;
use App\Models\User;
use App\Stores\Tenancy\MerchantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/** Snap to add: the seller photographs a pack and the form fills itself (docs/prompts/catalogue-templates.md, T6). */
class PhotoReadController
{
    public function __construct(
        private readonly PackReadService $reads,
        private readonly SellerCatalogService $catalog,
    ) {}

    public function status(Request $request): JsonResponse
    {
        $enabled = $this->reads->enabled();

        return response()->json(['data' => [
            'enabled' => $enabled,
            'remainingToday' => $enabled ? $this->reads->remainingToday($this->seller($request)) : 0,
            'maxPhotos' => (int) config('photo_read.max_photos', 4),
        ]]);
    }

    public function read(SellerReadPhotosRequest $request): JsonResponse
    {
        $seller = $this->seller($request);
        $barcode = trim((string) $request->input('barcode', ''));
        if ($barcode !== '') {
            $match = $this->catalog->barcode($seller, $barcode);
            if ($match['state'] !== 'none' && ! ($match['state'] === 'rejected' && ! $match['mine'])) {
                return response()->json([
                    'error' => ['code' => 'barcode_exists', 'message' => 'This barcode is already in the catalogue.'],
                    'data' => $match,
                ], 409);
            }
        }

        if (! $this->reads->enabled()) {
            return $this->error('photo_read_off', 'Reading photos is switched off. Fill the form yourself.', 503);
        }
        if ($this->reads->remainingToday($seller) < 1) {
            return $this->error('photo_read_limit', 'You have used today\'s photo reads. Fill the form yourself, or try again tomorrow.', 429);
        }

        /** @var User $user */
        $user = $request->user();
        /** @var list<UploadedFile> $files */
        $files = array_values(array_filter((array) $request->file('photos'), fn ($f) => $f instanceof UploadedFile));

        try {
            $read = $this->reads->read($files, $seller, $user, PackRead::SOURCE_SELLER_APP);
        } catch (PackReadFailed $e) {
            return $this->error('photo_read_failed', $e->getMessage(), 422);
        }

        return response()->json(['data' => $this->reads->present($read)], 201);
    }

    private function seller(Request $request): SellerProfile
    {
        $merchant = MerchantContext::access($request)?->merchant;
        abort_unless($merchant !== null, 403);

        return $merchant;
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message]], $status);
    }
}
