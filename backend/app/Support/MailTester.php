<?php

namespace App\Support;

use Illuminate\Support\Facades\Mail;

/**
 * Sends a plain test email right away (never queued) to check the live mail settings, and describes those
 * settings without revealing the password. Used by `php artisan mail:test` and Admin → Settings → Email.
 */
class MailTester
{
    /**
     * @return array<string, string>
     */
    public function summary(): array
    {
        $mailer = (string) config('mail.default');
        $settings = (array) config("mail.mailers.{$mailer}", []);
        $username = (string) ($settings['username'] ?? '');

        return array_filter([
            'Mailer' => $mailer,
            'Host' => (string) ($settings['host'] ?? ''),
            'Port' => (string) ($settings['port'] ?? ''),
            'Encryption' => (string) ($settings['scheme'] ?? $settings['encryption'] ?? ''),
            'Username' => $username !== '' ? $this->mask($username) : '',
            'Password' => array_key_exists('password', $settings) ? (filled($settings['password']) ? 'set' : 'not set') : '',
            'From' => trim(config('mail.from.name').' <'.config('mail.from.address').'>'),
        ], fn (string $value) => $value !== '');
    }

    /**
     * Whether the mailer in use delivers email at all ('log' and 'array' only keep it on the server).
     */
    public function delivers(): bool
    {
        return ! in_array((string) config('mail.default'), ['log', 'array'], true);
    }

    /**
     * The result to show: delivered to the mail server, or kept on the server by a log/array mailer.
     */
    public function resultFor(string $to): string
    {
        return $this->delivers()
            ? "Sent to {$to}. Check the inbox (and spam folder)."
            : 'Not delivered: the mailer is "'.config('mail.default').'", which only writes email to the server log. Set MAIL_MAILER=smtp in .env and run php artisan optimize.';
    }

    /**
     * @throws \Throwable the mail server's error, unchanged
     */
    public function send(string $to): void
    {
        $app = (string) config('app.name');
        $at = now()->timezone((string) config('app.display_timezone', 'Asia/Kolkata'))->format('d M Y, g:i A T');

        Mail::raw(
            "This is a test email from {$app} ({$this->host()}), sent at {$at}.\n\n"
            ."If you can read this, outgoing email works: order emails, password resets and seller notices will be delivered.\n\n"
            .'Mailer: '.config('mail.default').', from '.config('mail.from.address').'.',
            fn ($message) => $message->to($to)->subject("{$app}: test email"),
        );
    }

    protected function host(): string
    {
        return (string) (parse_url((string) config('app.url'), PHP_URL_HOST) ?: config('app.url'));
    }

    protected function mask(string $value): string
    {
        if (str_contains($value, '@')) {
            [$name, $domain] = explode('@', $value, 2);

            return mb_substr($name, 0, 2).str_repeat('*', max(1, mb_strlen($name) - 2)).'@'.$domain;
        }

        return mb_substr($value, 0, 2).str_repeat('*', max(1, mb_strlen($value) - 2));
    }
}
