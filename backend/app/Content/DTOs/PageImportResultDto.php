<?php

namespace App\Content\DTOs;

use App\Content\Models\ContentPage;
use App\Content\Models\ContentPageVersion;

readonly class PageImportResultDto
{
    /**
     * @param  array<int, string>  $warnings  What the import skipped or could not match on this install
     */
    public function __construct(
        public ContentPage $page,
        public ContentPageVersion $version,
        public int $sectionsCount,
        public int $importedMediaCount,
        public int $reusedMediaCount,
        public string $sourceFilename,
        public array $warnings = []
    ) {}
}
