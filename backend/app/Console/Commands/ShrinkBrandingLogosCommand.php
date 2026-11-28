<?php

namespace App\Console\Commands;

use App\Branding\Services\BrandingService;
use Illuminate\Console\Command;

class ShrinkBrandingLogosCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'branding:shrink-logos';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Scale already-uploaded logos down to the size the site shows them (new uploads are scaled automatically)';

    /**
     * Execute the console command.
     */
    public function handle(BrandingService $branding): int
    {
        $shrunk = $branding->shrinkAllLogos();

        foreach ($shrunk as $slot) {
            $this->line("Shrank {$slot}");
        }

        $this->info(count($shrunk).' logo(s) scaled down.');

        return self::SUCCESS;
    }
}
