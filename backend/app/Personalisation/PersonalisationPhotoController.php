<?php

namespace App\Personalisation;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PersonalisationPhotoController
{
    /**
     * A customer's personalisation photo, through a signed link from an order or cart page.
     */
    public function __invoke(Request $request, PersonalisationService $personalisation): StreamedResponse
    {
        abort_unless($request->hasValidSignature(), 403);

        $path = (string) $request->query('path');
        abort_unless($personalisation->photoExists($path), 404);

        return Storage::disk(PersonalisationService::DISK)->response($path, null, [
            'Cache-Control' => 'private, max-age=600',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
