<?php

namespace App\Personalisation;

use App\Models\Product;
use Illuminate\Validation\ValidationException;

/**
 * The seller's "Made to order" editor on the product create and edit pages: whether the product asks customers for
 * details, and which. The rows are checked by PersonalisationRules; resources/views/components/seller/personalisation-editor
 * draws them.
 */
trait EditsPersonalisationFields
{
    public bool $madeToOrder = false;

    /** @var list<array{label: string, type: string, required: bool, max: int|string, help: string, placeholder: string}> */
    public array $personalisationFields = [];

    /**
     * Ready-made rows sellers start from.
     *
     * @var array<string, array{label: string, type: string, required: bool, max: int, help: string, placeholder: string}>
     */
    protected array $personalisationPresets = [
        'names' => ['label' => 'Names', 'type' => 'text', 'required' => true, 'max' => 40, 'help' => 'Exactly as they should appear on the product.', 'placeholder' => 'e.g. Rahul & Priya'],
        'message' => ['label' => 'Message', 'type' => 'text', 'required' => false, 'max' => 60, 'help' => '', 'placeholder' => 'e.g. Happy Birthday!'],
        'date' => ['label' => 'Date', 'type' => 'date', 'required' => false, 'max' => 40, 'help' => 'For example the birthday or anniversary.', 'placeholder' => ''],
        'photo' => ['label' => 'Your photo', 'type' => 'photo', 'required' => true, 'max' => 40, 'help' => 'A clear, well-lit photo.', 'placeholder' => ''],
        'text' => ['label' => '', 'type' => 'text', 'required' => false, 'max' => 40, 'help' => '', 'placeholder' => ''],
    ];

    /**
     * @param  array<string, mixed>|null  $personalisation
     */
    public function fillPersonalisation(?array $personalisation): void
    {
        $this->personalisationFields = [];
        foreach (app(PersonalisationService::class)->fieldsFor($this->personalisationHolder($personalisation)) as $field) {
            $this->personalisationFields[] = [
                'label' => $field['label'],
                'type' => $field['type'],
                'required' => $field['required'],
                'max' => $field['max'] ?? PersonalisationRules::TEXT_DEFAULT_MAX,
                'help' => $field['help'] ?? '',
                'placeholder' => $field['placeholder'] ?? '',
            ];
        }
        $this->madeToOrder = $this->personalisationFields !== [];
    }

    public function addPersonalisationField(string $preset = 'text'): void
    {
        if (count($this->personalisationFields) >= PersonalisationRules::MAX_FIELDS) {
            return;
        }
        if ($preset === 'photo' && collect($this->personalisationFields)->contains('type', 'photo')) {
            return;
        }

        $this->madeToOrder = true;
        $this->personalisationFields[] = $this->personalisationPresets[$preset] ?? $this->personalisationPresets['text'];
    }

    public function removePersonalisationField(int $index): void
    {
        unset($this->personalisationFields[$index]);
        $this->personalisationFields = array_values($this->personalisationFields);
        $this->resetValidation('personalisationFields*');
    }

    public function updatedMadeToOrder(bool $on): void
    {
        if ($on && $this->personalisationFields === []) {
            $this->addPersonalisationField('names');
        }
    }

    /**
     * The product's personalisation to save, checked against the rules: null for a product sold as it is.
     *
     * @return array{fields: list<array<string, mixed>>}|null
     *
     * @throws ValidationException keyed personalisationFields.{index}.{attribute}
     */
    public function personalisationToSave(): ?array
    {
        if (! $this->madeToOrder || $this->personalisationFields === []) {
            return null;
        }

        return ['fields' => app(PersonalisationRules::class)->clean($this->personalisationFields)];
    }

    /**
     * Like personalisationToSave(), for autosaves: false when the rows do not pass yet, so the stored value is kept.
     *
     * @return array{fields: list<array<string, mixed>>}|false|null
     */
    public function personalisationToAutosave(): array|false|null
    {
        try {
            return $this->personalisationToSave();
        } catch (ValidationException) {
            return false;
        }
    }

    /**
     * @param  array<string, mixed>|null  $personalisation
     */
    private function personalisationHolder(?array $personalisation): Product
    {
        return (new Product)->forceFill(['personalisation' => $personalisation]);
    }
}
