<?php

namespace App\Console\Commands;

use App\Support\MailTester;
use Illuminate\Console\Command;
use Throwable;

class MailTestCommand extends Command
{
    protected $signature = 'mail:test {to : Email address to send the test to}';

    protected $description = 'Send a test email now with the live mail settings and show the result';

    public function handle(MailTester $tester): int
    {
        $to = (string) $this->argument('to');
        if (! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $this->error("Not an email address: {$to}");

            return self::INVALID;
        }

        $this->table(['Setting', 'Value'], collect($tester->summary())->map(fn ($v, $k) => [$k, $v])->values()->all());

        try {
            $tester->send($to);
        } catch (Throwable $e) {
            $this->error('Not sent: '.$e->getMessage());

            return self::FAILURE;
        }

        if (! $tester->delivers()) {
            $this->warn($tester->resultFor($to));

            return self::FAILURE;
        }

        $this->info($tester->resultFor($to));

        return self::SUCCESS;
    }
}
