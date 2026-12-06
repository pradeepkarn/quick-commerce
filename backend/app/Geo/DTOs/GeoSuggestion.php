<?php

namespace App\Geo\DTOs;

/** One search suggestion (PlaceSuggestion in packages/types). */
final readonly class GeoSuggestion
{
    public function __construct(
        public string $placeId,
        public string $title,
        public string $subtitle,
    ) {}

    /** @return array{placeId: string, title: string, subtitle: string} */
    public function toArray(): array
    {
        return ['placeId' => $this->placeId, 'title' => $this->title, 'subtitle' => $this->subtitle];
    }
}
