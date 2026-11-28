<?php

namespace App\Exports\Http\Controllers;

use App\Exports\Models\Export;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExportDownloadController extends Controller
{
    public function __invoke(Export $export): StreamedResponse
    {
        Gate::authorize('download', $export);

        $disk = Storage::disk((string) config('exports.disk', 'local'));

        abort_unless($export->isDownloadable() && $disk->exists((string) $export->file_path), 404);

        if ($export->downloaded_at === null) {
            $export->forceFill(['downloaded_at' => now()])->save();
        }

        return $disk->download((string) $export->file_path, $export->downloadName(), [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
