<?php

namespace App\Ai\Services;

use App\Ai\AiAccess;
use App\Ai\Contracts\VisionModel;
use App\Ai\Exceptions\AiRequestFailed;
use App\Ai\Models\AiRequest;
use App\Ai\Support\AiImagePreparer;
use App\Models\SellerProfile;
use App\Models\Vertical;
use Illuminate\Support\Collection;

/**
 * For a seller unsure which category a product belongs in: from a photo and/or a few words, suggests up to three
 * of the site's own active verticals. Anything the AI names that is not one of them is thrown away, and the seller
 * always makes the choice.
 */
class CategorySuggester
{
    public const MAX_SUGGESTIONS = 3;

    public function __construct(
        protected VisionModel $model,
        protected AiAccess $access,
        protected AiImagePreparer $images,
    ) {}

    /**
     * @param  string|null  $photoPath  a local file path (e.g. the seller's temporary upload)
     * @return Collection<int, Vertical> best match first
     *
     * @throws AiRequestFailed
     */
    public function suggest(SellerProfile $seller, ?string $photoPath, string $words): Collection
    {
        $words = trim(mb_substr($words, 0, 300));
        $photo = $photoPath ? $this->images->fromPath($photoPath) : null;
        if ($photo === null && mb_strlen($words) < 3) {
            throw new AiRequestFailed('Add a photo or a few words about the product.');
        }

        $verticals = Vertical::with('category')->where('is_active', true)->orderBy('id')->get();
        if ($verticals->isEmpty()) {
            throw new AiRequestFailed('There are no categories to choose from yet.');
        }

        $list = $verticals->map(fn (Vertical $v) => "{$v->id}: {$v->breadcrumbString()}")->implode("\n");
        $prompt = "Categories (id: path):\n{$list}\n\n"
            .($words !== '' ? "The seller describes the product as: \"{$words}\"\n\n" : '')
            .($photo ? 'The photo shows the product. ' : '')
            .'Pick up to '.self::MAX_SUGGESTIONS.' category ids from the list that fit this product, best match first. '
            .'Only use ids from the list. Return an empty list if none fit.';

        $answer = $this->access->run($seller, AiRequest::FEATURE_CATEGORY_SUGGEST, null, $this->model->name(),
            fn () => $this->model->json(
                'You sort products into the categories of Khilauna, an Indian marketplace for toys and kids\' products. Answer only with category ids from the list you are given.',
                $prompt,
                $photo ? [$photo] : [],
                [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['category_ids'],
                    'properties' => ['category_ids' => ['type' => 'array', 'items' => ['type' => 'integer']]],
                ],
            ));

        // Shown to the seller at once
        $this->access->markDelivered();

        $byId = $verticals->keyBy('id');

        return collect(is_array($answer['category_ids'] ?? null) ? $answer['category_ids'] : [])
            ->filter(fn ($id) => is_numeric($id) && $byId->has((int) $id))
            ->map(fn ($id) => $byId->get((int) $id))
            ->unique('id')
            ->take(self::MAX_SUGGESTIONS)
            ->values();
    }
}
