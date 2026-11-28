<?php

namespace App\Ai\Support;

use Illuminate\Support\Str;

/**
 * A seller's short note to AI about their product photos ("wooden base, warm white light, 15 cm tall").
 *
 * Kept safe from misuse: plain text only and at most 300 characters; no links, email addresses or phone numbers
 * (the listing must not carry contact details); no attempts to give AI new orders. AI also receives it marked as
 * information, not instructions, and what it writes is still cleaned by ClaimFilter.
 */
final class SellerNote
{
    public const MAX_LENGTH = 300;

    /** Phrases that try to change what AI is told to do */
    private const ORDERS = [
        '/\bignore\b.{0,40}\b(instructions?|rules?|above|previous|everything)\b/i',
        '/\b(disregard|forget|override|bypass)\b.{0,40}\b(instructions?|rules?|above|previous)\b/i',
        '/\bsystem\s*prompt\b/i',
        '/\byou\s+are\s+now\b/i',
        '/\b(act|behave|pretend)\s+(as|like)\b/i',
        '/\bnew\s+(instructions?|rules?)\b/i',
        '/\bdo\s+not\s+follow\b/i',
        '/\bjailbreak\b/i',
    ];

    /**
     * The note as plain text on one paragraph: no markup, no control characters, single spaces.
     */
    public static function clean(?string $note): string
    {
        $text = strip_tags((string) $note);
        $text = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text) ?? '';

        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    /**
     * Why this cleaned note cannot be used, in words for the seller, or null when it can.
     */
    public static function problem(string $note): ?string
    {
        if ($note === '') {
            return null;
        }
        if (Str::length($note) > self::MAX_LENGTH) {
            return 'Keep the note under '.self::MAX_LENGTH.' characters.';
        }
        // Emails first: their domain would otherwise read as a link
        if (preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $note)) {
            return 'Leave out email addresses. Tell AI about the product only.';
        }
        if (preg_match('#(https?://|www\.|\b[a-z0-9-]+\.(com|in|net|org|co|shop|store|link|io)\b)#i', $note)) {
            return 'Leave out links. Tell AI about the product only.';
        }
        if (preg_match('/(\+?\d[\s-]?){10,}/', $note)) {
            return 'Leave out phone numbers. Tell AI about the product only.';
        }
        foreach (self::ORDERS as $pattern) {
            if (preg_match($pattern, $note)) {
                return 'The note can only describe the product, like its size, material or what is included.';
            }
        }

        return null;
    }
}
