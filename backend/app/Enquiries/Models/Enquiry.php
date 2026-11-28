<?php

namespace App\Enquiries\Models;

use App\Enquiries\Enums\EnquiryStatus;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A bulk or corporate enquiry (docs/prompts/bulk-orders.md). The conversation is its support ticket.
 *
 * @property int $id
 * @property string $reference ENQ-2026-0001
 * @property int $user_id
 * @property string $kind company|personal
 * @property string $occasion
 * @property string|null $company_name
 * @property string|null $gstin
 * @property bool $needs_po
 * @property list<array{product_id: int, title: string}>|null $products
 * @property string|null $custom_design
 * @property int $quantity
 * @property string $personalisation none|same|each
 * @property CarbonImmutable|null $needed_by
 * @property string $delivery one|many
 * @property int|null $delivery_count
 * @property string|null $delivery_cities
 * @property int|null $budget_per_piece rupees
 * @property string $packaging standard|wrapped|box
 * @property string|null $notes
 * @property list<array{kind: string, path: string, name: string, mime: string, size: int}>|null $files
 * @property EnquiryStatus $status
 * @property string|null $support_ticket_id
 * @property string|null $ticket_number
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read User $user
 */
class Enquiry extends Model
{
    public const MIN_QUANTITY = 10;

    public const KINDS = ['company' => 'For my company', 'personal' => 'For an event or family'];

    public const OCCASIONS = [
        'festival' => 'Diwali or another festival',
        'wedding' => 'Wedding or function',
        'birthday' => 'Birthday',
        'baby' => 'Baby shower or naming',
        'office' => 'Office event or employee gifts',
        'clients' => 'Gifts for clients',
        'other' => 'Something else',
    ];

    public const PERSONALISATION = [
        'none' => 'No personalisation',
        'same' => 'The same on every piece (a logo, a line of text or a date)',
        'each' => 'Different on each piece (names or photos)',
    ];

    public const DELIVERY = ['one' => 'All to one address', 'many' => 'To several addresses'];

    public const PACKAGING = ['standard' => 'Standard packing', 'wrapped' => 'Gift-wrapped', 'box' => 'Individual gift boxes'];

    protected $fillable = [
        'reference', 'user_id', 'kind', 'occasion', 'company_name', 'gstin', 'needs_po', 'products', 'custom_design',
        'quantity', 'personalisation', 'needed_by', 'delivery', 'delivery_count', 'delivery_cities', 'budget_per_piece',
        'packaging', 'notes', 'files', 'status', 'support_ticket_id', 'ticket_number',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'needs_po' => 'boolean',
            'products' => 'array',
            'files' => 'array',
            'needed_by' => 'immutable_date',
            'status' => EnquiryStatus::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isCompany(): bool
    {
        return $this->kind === 'company';
    }

    /**
     * The enquiry as plain text: the first message of its support case, and the admin's printable sheet.
     */
    public function summary(): string
    {
        $lines = ['Bulk / corporate enquiry '.$this->reference, ''];
        $add = function (string $label, ?string $value) use (&$lines) {
            if ($value !== null && $value !== '') {
                $lines[] = $label.': '.$value;
            }
        };

        $add('For', self::KINDS[$this->kind] ?? $this->kind);
        if ($this->isCompany()) {
            $add('Company', $this->company_name);
            $add('GSTIN', $this->gstin);
            $add('Purchase order number needed', $this->needs_po ? 'Yes' : 'No');
        }
        $add('Occasion', self::OCCASIONS[$this->occasion] ?? $this->occasion);
        $add('Designs', collect($this->products ?? [])->pluck('title')->implode('; ') ?: null);
        $add('Custom design', $this->custom_design);
        $add('Pieces', (string) $this->quantity);
        $add('Personalisation', self::PERSONALISATION[$this->personalisation] ?? $this->personalisation);
        $add('Needed by', $this->needed_by?->format('j M Y') ?? 'No fixed date');
        $add('Delivery', (self::DELIVERY[$this->delivery] ?? $this->delivery).($this->delivery === 'many' && $this->delivery_count ? ' ('.$this->delivery_count.' addresses)' : ''));
        $add('Cities', $this->delivery_cities);
        $add('Budget per piece', $this->budget_per_piece ? 'Rs '.number_format($this->budget_per_piece) : null);
        $add('Packaging', self::PACKAGING[$this->packaging] ?? $this->packaging);
        $add('Files', collect($this->files ?? [])->map(fn (array $f) => $f['name'])->implode(', ') ?: null);
        if ($this->notes) {
            $lines[] = '';
            $lines[] = 'Notes: '.$this->notes;
        }

        return implode("\n", $lines);
    }
}
