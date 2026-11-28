<?php

namespace App\Content\Http\Controllers;

use App\Content\Models\ContentPage;
use App\Content\Models\ContentPageVersion;
use App\Content\Services\PageExportService;
use App\Http\Controllers\Controller;
use App\Support\AdminPermissions;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PageExportController extends Controller
{
    use AuthorizesRequests;

    /**
     * Export a page to a downloadable ZIP archive.
     */
    public function export(
        ContentPage $page,
        Request $request,
        PageExportService $exportService
    ): BinaryFileResponse {
        abort_unless($request->user('admin')?->can(AdminPermissions::PAGES_MANAGE), 403);

        // Without ?version= the current draft is exported
        $version = $request->filled('version')
            ? ContentPageVersion::where('page_id', $page->id)->whereKey($request->integer('version'))->firstOrFail()
            : null;

        $zipPath = $exportService->export($page, $version);
        $downloadName = $exportService->generateFilename($page, $version);

        return response()->download($zipPath, $downloadName)->deleteFileAfterSend(true);
    }
}
