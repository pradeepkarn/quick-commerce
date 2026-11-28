<?php

namespace App\Console\Commands;

use App\SEO\Redirects\RedirectResolver;
use Illuminate\Console\Command;

/**
 * What happens to a list of addresses, e.g. a Google Search Console "Not found (404)" export (docs/prompts/redirects.md).
 * Read-only: it changes nothing and counts no hits.
 */
class CheckAddressesCommand extends Command
{
    protected $signature = 'seo:check-addresses
        {file=database/data/gsc-404-2026-11-09.txt : A text or CSV file with one address per line (lines starting with # are skipped)}
        {--only-404 : List only addresses that would still show page not found}';

    protected $description = 'Show where each address in a list goes: a redirect, a built-in rule, or still 404';

    public function handle(RedirectResolver $resolver): int
    {
        $file = base_path((string) $this->argument('file'));
        if (! is_file($file)) {
            $this->error("No file at {$file}");

            return self::FAILURE;
        }

        $rows = [];
        $counts = ['product' => 0, 'other' => 0, 'search' => 0, 'gone' => 0, 'not found' => 0];

        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim(explode(',', $line)[0], " \t\"");
            if ($line === '' || str_starts_with($line, '#') || ! preg_match('#^(https?://|/)#', $line)) {
                continue;
            }

            $path = (string) (parse_url($line, PHP_URL_PATH) ?: '/');
            $query = parse_url($line, PHP_URL_QUERY);
            $address = $path.($query ? '?'.$query : '');

            $outcome = $resolver->lookup($address);
            $kind = match (true) {
                $outcome === null => 'not found',
                $outcome['status'] === 410 => 'gone',
                str_contains((string) $outcome['url'], '/p/') => 'product',
                str_contains((string) $outcome['url'], 'q=') => 'search',
                default => 'other',
            };
            $counts[$kind]++;

            if (! $this->option('only-404') || $kind === 'not found') {
                $rows[] = [$address, $kind, $outcome ? (string) ($outcome['url'] ?? '410 Gone') : '404'];
            }
        }

        $this->table(['Address', 'Result', 'Goes to'], $rows);
        $this->info(sprintf(
            'Exact product: %d, other page: %d, search: %d, gone: %d, still 404: %d',
            $counts['product'], $counts['other'], $counts['search'], $counts['gone'], $counts['not found'],
        ));

        return $counts['not found'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
