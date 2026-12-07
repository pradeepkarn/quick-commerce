<?php

namespace App\Catalog\PhotoRead;

/**
 * Reads the printed details off photos of a product pack. One driver per AI provider (Gemini first); the fields and
 * their meaning are the same for every driver, see PackFields.
 */
interface PackReader
{
    public function provider(): string;

    public function model(): string;

    /**
     * @param  list<array{mime: string, bytes: string}>  $photos
     * @param  list<array{id: string, name: string, category: string}>  $productTypes  WaahShop's own product types to pick from
     *
     * @throws PackReadFailed
     */
    public function read(array $photos, array $productTypes): PackReading;
}
