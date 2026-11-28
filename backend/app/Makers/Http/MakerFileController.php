<?php

namespace App\Makers\Http;

use App\Makers\Models\Maker;
use App\Makers\Models\MakerConsent;
use App\Makers\Models\MakerSubmission;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * A maker's photo, or the photo of a signed consent form, for admin only (docs/prompts/artisan-makers.md, A1). Kept on
 * the private disk; never a public link.
 */
class MakerFileController
{
    public function __invoke(Maker $maker, string $kind, int $index): Response
    {
        $path = $kind === 'photo'
            ? ((array) $maker->photos)[$index] ?? null
            : MakerConsent::where('maker_id', $maker->id)->whereKey($index)->value('proof_path');

        abort_if(! is_string($path) || ! Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, [
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    /** A4b: a photo of a product a maker sent */
    public function submissionPhoto(MakerSubmission $submission, int $index): Response
    {
        return self::photoResponse($submission, $index);
    }

    public static function photoResponse(MakerSubmission $submission, int $index): Response
    {
        $path = $submission->photoList()[$index] ?? null;
        abort_if(! is_string($path) || ! Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, [
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }
}
