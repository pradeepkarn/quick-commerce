<?php

namespace App\Marketing;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * The few Brevo API calls marketing email needs (https://developers.brevo.com). The API key never leaves this class
 * and is never logged.
 */
class BrevoClient
{
    /** Contact attributes the site fills in, created in Brevo by the admin "Prepare Brevo" button. */
    public const ATTRIBUTES = [
        'STATE' => 'text',
        'ORDERS_COUNT' => 'float',
        'TOTAL_SPENT' => 'float',
        'FIRST_ORDER_DATE' => 'date',
        'LAST_ORDER_DATE' => 'date',
        'SIGNUP_SOURCE' => 'text',
    ];

    public function configured(): bool
    {
        return filled(config('services.brevo.api_key'));
    }

    /**
     * Adds or updates a contact and puts it in the given lists, subscribed to marketing email.
     *
     * @param  array<string, scalar|null>  $attributes
     * @param  list<int>  $listIds
     */
    public function upsertContact(string $email, array $attributes, array $listIds): void
    {
        $this->check($this->http()->post('contacts', [
            'email' => $email,
            'attributes' => (object) array_filter($attributes, fn ($v) => $v !== null && $v !== ''),
            'listIds' => $listIds,
            'updateEnabled' => true,
            'emailBlacklisted' => false,
        ]), 'save the contact');
    }

    /** Stops marketing email to this address in Brevo (order emails are unaffected). */
    public function unsubscribe(string $email): void
    {
        $response = $this->http()->put('contacts/'.rawurlencode($email).'?identifierType=email_id', ['emailBlacklisted' => true]);
        if ($response->status() === 404) {
            return; // never reached Brevo: nothing to stop
        }
        $this->check($response, 'unsubscribe the contact');
    }

    /**
     * Account name and plan, to test the connection.
     *
     * @return array{company: string, email: string, plan: string}
     */
    public function account(): array
    {
        $data = $this->check($this->http()->get('account'), 'read the account')->json();

        return [
            'company' => (string) ($data['companyName'] ?? ''),
            'email' => (string) ($data['email'] ?? ''),
            'plan' => (string) ($data['plan'][0]['type'] ?? ''),
        ];
    }

    /**
     * @return list<array{id: int, name: string, subscribers: int}>
     */
    public function lists(): array
    {
        $data = $this->check($this->http()->get('contacts/lists', ['limit' => 50, 'offset' => 0]), 'read the lists')->json();

        return array_values(array_map(fn ($l) => [
            'id' => (int) $l['id'],
            'name' => (string) $l['name'],
            'subscribers' => (int) ($l['uniqueSubscribers'] ?? $l['totalSubscribers'] ?? 0),
        ], $data['lists'] ?? []));
    }

    /** Creates a list in the first folder of the account (Brevo needs a folder). */
    public function createList(string $name): int
    {
        $folders = $this->check($this->http()->get('contacts/folders', ['limit' => 10, 'offset' => 0]), 'read the folders')->json('folders') ?? [];
        $folderId = $folders[0]['id'] ?? $this->check($this->http()->post('contacts/folders', ['name' => 'Khilauna']), 'create a folder')->json('id');

        return (int) $this->check($this->http()->post('contacts/lists', ['name' => $name, 'folderId' => (int) $folderId]), 'create the list')->json('id');
    }

    /**
     * Creates the site's contact attributes that are missing. Returns the names created.
     *
     * @return list<string>
     */
    public function ensureAttributes(): array
    {
        /** @var list<array{name?: string}> $attributes */
        $attributes = (array) ($this->check($this->http()->get('contacts/attributes'), 'read the attributes')->json('attributes') ?? []);
        $existing = array_map(fn (array $a) => strtoupper((string) ($a['name'] ?? '')), $attributes);

        $created = [];
        foreach (self::ATTRIBUTES as $name => $type) {
            if (in_array($name, $existing, true)) {
                continue;
            }
            $this->check($this->http()->post('contacts/attributes/normal/'.$name, ['type' => $type]), 'create the attribute '.$name);
            $created[] = $name;
        }

        return $created;
    }

    protected function http(): PendingRequest
    {
        if (! $this->configured()) {
            throw new RuntimeException('Brevo is not connected: BREVO_API_KEY is not set on the server.');
        }

        return Http::baseUrl(rtrim((string) config('services.brevo.base_url'), '/').'/')
            ->withHeaders(['api-key' => (string) config('services.brevo.api_key')])
            ->acceptJson()
            ->asJson()
            ->timeout(15)
            ->connectTimeout(5);
    }

    protected function check(Response $response, string $what): Response
    {
        if ($response->successful()) {
            return $response;
        }

        $message = (string) ($response->json('message') ?? $response->reason());
        throw new RuntimeException("Brevo could not {$what} (HTTP {$response->status()}): ".mb_substr($message, 0, 300));
    }
}
