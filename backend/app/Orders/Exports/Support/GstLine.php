<?php

namespace App\Orders\Exports\Support;

/**
 * One line of a tax invoice or credit note, as the GST reports add them up. Amounts in paise, always positive;
 * $sign is -1 for credit notes.
 */
final readonly class GstLine
{
    public function __construct(
        public string $month,
        public bool $isCreditNote,
        public string $documentNumber,
        public string $placeOfSupply,
        public bool $interState,
        public ?string $hsn,
        public float $rate,
        public int $units,
        public int $taxable,
        public int $gst,
        public string $title,
    ) {}

    public function sign(): int
    {
        return $this->isCreditNote ? -1 : 1;
    }

    /**
     * @return array{cgst: int, sgst: int, igst: int}
     */
    public function split(): array
    {
        if ($this->interState) {
            return ['cgst' => 0, 'sgst' => 0, 'igst' => $this->gst];
        }

        $cgst = intdiv($this->gst, 2);

        return ['cgst' => $cgst, 'sgst' => $this->gst - $cgst, 'igst' => 0];
    }

    /**
     * "18" or "12.5", as GST rates are written.
     */
    public function rateLabel(): string
    {
        return rtrim(rtrim(number_format($this->rate, 2, '.', ''), '0'), '.');
    }
}
