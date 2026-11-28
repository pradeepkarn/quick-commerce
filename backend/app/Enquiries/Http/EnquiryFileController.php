<?php

namespace App\Enquiries\Http;

use App\Enquiries\Models\Enquiry;
use App\Enquiries\Services\EnquiryService;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * An enquiry's file for the team. Always a download (never shown inline), so an uploaded SVG or PDF cannot run in the
 * admin's browser.
 */
class EnquiryFileController
{
    public function __invoke(Enquiry $enquiry, int $index): StreamedResponse
    {
        $file = ($enquiry->files ?? [])[$index] ?? null;
        abort_unless(is_array($file) && str_starts_with((string) $file['path'], 'enquiries/'.$enquiry->id.'/') && Storage::disk(EnquiryService::DISK)->exists($file['path']), 404);

        return Storage::disk(EnquiryService::DISK)->download($file['path'], $enquiry->reference.'-'.EnquiryService::safeName((string) $file['name']), [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
