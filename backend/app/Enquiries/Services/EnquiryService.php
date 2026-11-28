<?php

namespace App\Enquiries\Services;

use App\Enquiries\Enums\EnquiryStatus;
use App\Enquiries\Models\Enquiry;
use App\Enums\ProductQcStatus;
use App\Mail\EnquiryReceivedMail;
use App\Models\Admin;
use App\Models\Product;
use App\Models\User;
use App\Personalisation\PersonalisationRules;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Bulk and corporate enquiries (docs/prompts/bulk-orders.md): checks the answers, keeps the files on the private disk
 * and saves the enquiry. The support case for its conversation is opened by the page (Helpdesk is used only there).
 */
class EnquiryService
{
    public const DISK = 'local';

    public const MAX_PRODUCTS = 5;

    public const MAX_REFERENCES = 5;

    public const SENSITIVE = 'Please leave out phone numbers, email, UPI, ID, bank or card details. We reply to you here, on the website.';

    public function __construct(private readonly PersonalisationRules $rules) {}

    /**
     * Checks and tidies the answers (not the files).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function validate(array $data): array
    {
        $company = ($data['kind'] ?? null) === 'company';
        $clean = Validator::make($data, [
            'kind' => ['required', Rule::in(array_keys(Enquiry::KINDS))],
            'occasion' => ['required', Rule::in(array_keys(Enquiry::OCCASIONS))],
            'company_name' => [$company ? 'required' : 'nullable', 'string', 'max:120'],
            'gstin' => ['nullable', 'string', 'regex:/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/'],
            'needs_po' => ['boolean'],
            'product_ids' => ['array', 'max:'.self::MAX_PRODUCTS],
            'product_ids.*' => ['integer'],
            'custom_design' => ['nullable', 'string', 'max:500'],
            'quantity' => ['required', 'integer', 'min:'.Enquiry::MIN_QUANTITY, 'max:100000'],
            'personalisation' => ['required', Rule::in(array_keys(Enquiry::PERSONALISATION))],
            'needed_by' => ['nullable', 'date', 'after_or_equal:'.now()->addDays(3)->toDateString()],
            'delivery' => ['required', Rule::in(array_keys(Enquiry::DELIVERY))],
            'delivery_count' => [($data['delivery'] ?? null) === 'many' ? 'required' : 'nullable', 'integer', 'min:2', 'max:100000'],
            'delivery_cities' => ['nullable', 'string', 'max:200'],
            'budget_per_piece' => ['nullable', 'integer', 'min:50', 'max:1000000'],
            'packaging' => ['required', Rule::in(array_keys(Enquiry::PACKAGING))],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], [
            'company_name.required' => 'Add your company name.',
            'gstin.regex' => 'Check the GSTIN: 15 characters, like 27ABCDE1234F1Z5.',
            'quantity.min' => 'Bulk enquiries start at '.Enquiry::MIN_QUANTITY.' pieces. For fewer, add them to your cart as usual.',
            'needed_by.after_or_equal' => 'Choose a date at least 3 days from today, so we can check it can be made in time.',
            'delivery_count.required' => 'How many addresses?',
            'delivery_count.min' => 'Several addresses means 2 or more.',
            'product_ids.max' => 'Pick up to '.self::MAX_PRODUCTS.' designs; tell us about others in the notes.',
        ])->validate();

        $productIds = array_values(array_unique(array_map('intval', $clean['product_ids'] ?? [])));
        if ($productIds === [] && blank($clean['custom_design'] ?? null)) {
            throw ValidationException::withMessages(['product_ids' => 'Pick a design from the shop or tell us what you would like.']);
        }

        foreach (['company_name', 'custom_design', 'delivery_cities', 'notes'] as $field) {
            if (filled($clean[$field] ?? null) && $this->rules->answerProblem((string) $clean[$field]) !== null) {
                throw ValidationException::withMessages([$field => self::SENSITIVE]);
            }
        }

        return [
            'kind' => $clean['kind'],
            'occasion' => $clean['occasion'],
            'company_name' => $company ? trim((string) $clean['company_name']) : null,
            'gstin' => $company && filled($clean['gstin'] ?? null) ? strtoupper(trim((string) $clean['gstin'])) : null,
            'needs_po' => $company && (bool) ($clean['needs_po'] ?? false),
            'products' => $this->products($productIds),
            'custom_design' => filled($clean['custom_design'] ?? null) ? Str::squish((string) $clean['custom_design']) : null,
            'quantity' => (int) $clean['quantity'],
            'personalisation' => $clean['personalisation'],
            'needed_by' => $clean['needed_by'] ?? null,
            'delivery' => $clean['delivery'],
            'delivery_count' => $clean['delivery'] === 'many' ? (int) $clean['delivery_count'] : null,
            'delivery_cities' => filled($clean['delivery_cities'] ?? null) ? Str::squish((string) $clean['delivery_cities']) : null,
            'budget_per_piece' => filled($clean['budget_per_piece'] ?? null) ? (int) $clean['budget_per_piece'] : null,
            'packaging' => $clean['packaging'],
            'notes' => filled($clean['notes'] ?? null) ? trim((string) $clean['notes']) : null,
        ];
    }

    /**
     * Livewire rules for the files.
     *
     * @return array<string, list<string>>
     */
    public static function fileRules(): array
    {
        // Both the file's own name and its content must be an allowed type ("extensions" and "mimes").
        // No .xls (old Excel files can carry macros); SVG and PDF are only ever downloaded, never shown in a page.
        return [
            'logo' => ['nullable', 'file', 'extensions:png,jpg,jpeg,webp,svg,pdf', 'mimes:png,jpg,jpeg,webp,svg,pdf', 'max:5120'],
            'namesList' => ['nullable', 'file', 'extensions:csv,xlsx', 'mimes:csv,txt,xlsx', 'max:2048'],
            'references' => ['array', 'max:'.self::MAX_REFERENCES],
            'references.*' => ['file', 'extensions:png,jpg,jpeg,webp', 'mimes:png,jpg,jpeg,webp', 'max:5120'],
        ];
    }

    /** The extension a stored file gets, from what its content is, per kind of file (never the visitor's name). */
    private const SAFE_EXTENSIONS = [
        'logo' => ['png', 'jpg', 'jpeg', 'webp', 'svg', 'pdf'],
        'names' => ['csv', 'txt', 'xlsx'],
        'reference' => ['png', 'jpg', 'jpeg', 'webp'],
    ];

    /**
     * Whether the file's bytes really are an allowed type for its kind (read from the content, not the name).
     */
    public static function contentAllowed(UploadedFile $file, string $kind): bool
    {
        $path = $file->getRealPath();
        if ($path === false || ! is_file($path)) {
            return false;
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        $extension = strtolower($file->getClientOriginalExtension());

        return match ($kind) {
            'reference' => in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true) && @getimagesize($path) !== false,
            'logo' => (in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true) && @getimagesize($path) !== false)
                || $mime === 'application/pdf'
                || ($extension === 'svg' && in_array($mime, ['image/svg+xml', 'text/xml', 'application/xml', 'text/plain'], true) && str_contains((string) file_get_contents($path, length: 4096), '<svg')),
            'names' => ($extension === 'csv' && in_array($mime, ['text/plain', 'text/csv', 'application/csv'], true))
                || ($extension === 'xlsx' && in_array($mime, ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'], true)),
            default => false,
        };
    }

    /**
     * A file name that is safe to show and to use in a download: letters, digits, dot, dash, underscore and spaces.
     */
    public static function safeName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = (string) preg_replace('/[^\pL\pN._\- ]+/u', '_', $name);
        $name = trim((string) preg_replace('/_{2,}/', '_', $name), ' ._');

        return Str::limit($name !== '' ? $name : 'file', 100, '');
    }

    /**
     * Only files in this visitor's own draft folder or this enquiry's folder may be moved into an enquiry or removed.
     */
    public static function isDraftPath(string $path, string $folder): bool
    {
        return $folder !== '' && str_starts_with($path, rtrim($folder, '/').'/') && ! str_contains($path, '..') && basename($path) === substr($path, strlen(rtrim($folder, '/')) + 1);
    }

    /**
     * Deletes drafts that were never sent (a visitor who did not sign in), older than $hours.
     */
    public function pruneDrafts(int $hours = 48): int
    {
        $disk = Storage::disk(self::DISK);
        $cutoff = now()->subHours($hours)->getTimestamp();
        $deleted = 0;
        foreach ($disk->directories('enquiry-drafts') as $folder) {
            $files = $disk->files($folder);
            $newest = collect($files)->map(fn (string $f) => $disk->lastModified($f))->max() ?? 0;
            if ($newest < $cutoff) {
                $disk->deleteDirectory($folder);
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * Keeps the uploads on the private disk under $folder.
     *
     * @param  array<int, UploadedFile>  $references
     * @return list<array{kind: string, path: string, name: string, mime: string, size: int}>
     */
    public function storeFiles(string $folder, ?UploadedFile $logo, ?UploadedFile $namesList, array $references): array
    {
        $stored = [];
        $keep = function (string $kind, UploadedFile $file) use ($folder, &$stored) {
            // From the content (guessed), within the allowed list for this kind; else the file is not kept
            $extension = strtolower((string) $file->guessExtension());
            if (! in_array($extension, self::SAFE_EXTENSIONS[$kind], true)) {
                $client = strtolower($file->getClientOriginalExtension());
                $extension = $kind === 'names' && $client === 'csv' && in_array($extension, ['txt', 'csv', ''], true) ? 'csv' : '';
            }
            if ($extension === '') {
                return;
            }
            $path = $file->storeAs($folder, $kind.'-'.Str::random(16).'.'.$extension, self::DISK);
            if ($path !== false) {
                $stored[] = [
                    'kind' => $kind,
                    'path' => $path,
                    'name' => self::safeName($file->getClientOriginalName()),
                    'mime' => (string) $file->getMimeType(),
                    'size' => (int) $file->getSize(),
                ];
            }
        };

        if ($logo) {
            $keep('logo', $logo);
        }
        if ($namesList) {
            $keep('names', $namesList);
        }
        foreach (array_slice($references, 0, self::MAX_REFERENCES) as $file) {
            $keep('reference', $file);
        }

        return $stored;
    }

    /**
     * Saves the enquiry; files kept earlier (for a visitor who then signed in) move into the enquiry's own folder.
     *
     * @param  array<string, mixed>  $data  from validate()
     * @param  list<array{kind: string, path: string, name: string, mime: string, size: int}>  $files
     */
    public function create(User $user, array $data, array $files): Enquiry
    {
        return DB::transaction(function () use ($user, $data, $files) {
            $enquiry = Enquiry::create([...$data, 'user_id' => $user->id, 'reference' => $this->nextReference(), 'status' => EnquiryStatus::New, 'files' => []]);

            $moved = [];
            foreach ($files as $file) {
                // Only files from an enquiry draft folder; anything else on the disk is never touched
                if (! str_starts_with($file['path'], 'enquiry-drafts/') || str_contains($file['path'], '..')) {
                    continue;
                }
                $target = 'enquiries/'.$enquiry->id.'/'.basename($file['path']);
                if ($file['path'] !== $target && Storage::disk(self::DISK)->exists($file['path'])) {
                    Storage::disk(self::DISK)->move($file['path'], $target);
                }
                $moved[] = [...$file, 'path' => $target];
            }
            $enquiry->update(['files' => $moved]);

            return $enquiry;
        });
    }

    public function linkTicket(Enquiry $enquiry, string $ticketId, string $ticketNumber): void
    {
        $enquiry->update(['support_ticket_id' => $ticketId, 'ticket_number' => $ticketNumber]);
    }

    /**
     * Emails the active admins who can see support about a new enquiry.
     */
    public function notifyTeam(Enquiry $enquiry): void
    {
        Admin::query()->where('is_active', true)->get()
            ->filter(fn (Admin $admin) => filled($admin->email) && $admin->can('support.view'))
            ->each(fn (Admin $admin) => Mail::to($admin->email)->queue(new EnquiryReceivedMail($enquiry)));
    }

    public function setStatus(Enquiry $enquiry, EnquiryStatus $status): void
    {
        $enquiry->update(['status' => $status]);
    }

    /**
     * Designs picked from the shop: only approved products, with their current titles.
     *
     * @param  list<int>  $ids
     * @return list<array{product_id: int, title: string}>
     */
    public function products(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $products = Product::query()->whereIn('id', $ids)->where('qc_status', ProductQcStatus::Approved)->get(['id', 'title'])->keyBy('id');

        return array_values(collect($ids)->map(fn (int $id) => $products->get($id))->filter()
            ->map(fn (Product $p) => ['product_id' => (int) $p->id, 'title' => (string) $p->title])->all());
    }

    protected function nextReference(): string
    {
        $year = now()->year;
        $prefix = 'ENQ-'.$year.'-';
        $last = Enquiry::query()->where('reference', 'like', $prefix.'%')->lockForUpdate()->orderByDesc('id')->value('reference');
        $next = $last ? ((int) substr($last, strlen($prefix))) + 1 : 1;

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }
}
