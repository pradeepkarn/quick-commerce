<?php

namespace App\Ai\Support;

use Illuminate\Support\Str;

/**
 * Keeps claims only a seller can vouch for out of AI-written text: safety, certification, testing, age ranges,
 * warranties, "best", "original" or "cheapest", and (for blog posts) prices, which change. A sentence, list item
 * or heading with one is dropped rather than reworded.
 */
class ClaimFilter
{
    /**
     * Words that mark a claim AI cannot know. Words of four letters or fewer must stand alone ("bis", not "biscuit").
     */
    public const UNVERIFIABLE = [
        'bis', 'isi', 'certified', 'certification', 'certificate', 'non-toxic', 'nontoxic', 'non toxic', 'toxin-free',
        'bpa-free', 'bpa free', 'lead-free', 'lead free', 'food-grade', 'food grade', 'safe for', '100% safe',
        'child-safe', 'child safe', 'baby-safe', 'baby safe', 'approved', 'tested', 'ce marked', 'astm', 'en71',
        'guarantee', 'warranty', 'best', 'no.1', 'number one', '#1', 'cheapest', 'lowest price', 'original',
        'genuine', 'authentic', 'doctor', 'recommended by', 'age', 'ages', 'aged',
    ];

    public function unverifiable(string $text): bool
    {
        $haystack = ' '.Str::lower($text).' ';

        // Age ranges such as "3+", "3 years" or "18 months" are the seller's call
        if (preg_match('/\d+\s*(\+|yrs?\b|years?\b|months?\b)/u', $haystack) === 1) {
            return true;
        }

        foreach (self::UNVERIFIABLE as $word) {
            $needle = Str::lower($word);
            $found = mb_strlen($needle) <= 4
                ? preg_match('/(?<![\p{L}\p{N}])'.preg_quote($needle, '/').'(?![\p{L}\p{N}])/u', $haystack) === 1
                : str_contains($haystack, $needle);
            if ($found) {
                return true;
            }
        }

        return false;
    }

    /**
     * Rupee amounts and price talk: "₹499", "Rs. 499", "INR 499", "499/-", "priced at".
     */
    public function mentionsPrice(string $text): bool
    {
        return preg_match('/₹|\b(rs\.?|inr)\s*\d|\d\s*\/-|\bpric(e|ed|es|ing)\b|\bdiscount|\b\d+\s*%\s*off\b/iu', $text) === 1;
    }

    /**
     * The sentences of a line that may stay: without unverifiable claims or prices, and without leftover scraps
     * such as a lone "199.". "Rs." and "No." do not end a sentence.
     */
    public function keepSentences(string $text): string
    {
        return collect(preg_split('/(?<=[.!?])(?<![Rr]s\.)(?<![Nn]o\.)\s+/u', trim($text)) ?: [])
            ->reject(fn (string $sentence) => $this->unverifiable($sentence)
                || $this->mentionsPrice($sentence)
                || preg_match('/\p{L}{2,}/u', $sentence) !== 1)
            ->implode(' ');
    }

    /**
     * One plain line: no markdown bullets or emphasis, no emoji, single spaces.
     */
    public function oneLine(string $text): string
    {
        $text = preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}]/u', '', $text) ?? $text;
        $text = str_replace(['**', '__', '`'], '', $text);
        $text = preg_replace('/^\s*[-*•]\s*/u', '', $text) ?? $text;

        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    /**
     * Markdown with unverifiable or price sentences, list items and headings removed. Lines holding only
     * [[...]] codes are kept as they are. Emoji are removed everywhere.
     */
    public function cleanMarkdown(string $markdown): string
    {
        $markdown = preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}]/u', '', $markdown) ?? $markdown;
        $out = [];

        foreach (preg_split('/\R/', $markdown) ?: [] as $line) {
            $trimmed = trim($line);

            if ($trimmed === '' || preg_match('/^(\[\[[a-z]+:[^\]\s]+\]\]\s*)+$/i', $trimmed)) {
                $out[] = $trimmed;

                continue;
            }

            // Headings and list items stand or fall whole
            if (preg_match('/^(#{1,6}\s|[-*+]\s|\d+\.\s|>\s?)/', $trimmed)) {
                if (! $this->unverifiable($trimmed) && ! $this->mentionsPrice($trimmed)) {
                    $out[] = $trimmed;
                }

                continue;
            }

            // A paragraph line loses only its bad sentences
            $kept = $this->keepSentences($trimmed);
            if ($kept !== '') {
                $out[] = $kept;
            }
        }

        // No runs of blank lines left behind by removed lines
        return trim(preg_replace('/\n{3,}/', "\n\n", implode("\n", $out)) ?? '');
    }
}
