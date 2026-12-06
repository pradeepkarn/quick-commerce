<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Removes customer accounts nobody ever used: never verified (by email or mobile), no orders, no seller profile, not
 * added as store staff or a rider, and older than a week. Sign-up bots leave exactly these behind. Runs daily (routes/console.php).
 */
class PruneUnverifiedUsersCommand extends Command
{
    protected $signature = 'users:prune-unverified
        {--days=7 : Only accounts at least this many days old}
        {--dry-run : List what would be removed without removing it}';

    protected $description = 'Delete never-verified, never-used customer accounts older than a week';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));

        $query = User::query()
            ->whereNull('email_verified_at')
            ->whereNull('phone_verified_at')
            ->where('created_at', '<', now()->subDays($days))
            // Hidden (test or archived) orders count too: those accounts are kept
            ->whereDoesntHave('orders')
            ->whereDoesntHave('sellerProfile')
            // Staff and riders an owner added by mobile number wait here until their first sign-in
            ->whereDoesntHave('riderProfile')
            ->whereNotExists(fn ($staff) => $staff->selectRaw('1')->from('store_staff')->whereColumn('store_staff.user_id', 'users.id'));

        $users = $query->get(['id', 'name', 'email', 'created_at']);

        if ($this->option('dry-run')) {
            $this->table(['ID', 'Name', 'Email', 'Created'], $users->map(fn (User $u) => [$u->id, $u->name, $u->email, $u->created_at])->all());
            $this->info("{$users->count()} account(s) would be removed.");

            return self::SUCCESS;
        }

        $removed = 0;
        foreach ($users as $user) {
            try {
                $user->delete();
                $removed++;
            } catch (Throwable $e) {
                Log::warning('Could not prune unverified user', ['user_id' => $user->id, 'error' => $e->getMessage()]);
            }
        }

        $this->info("Removed {$removed} never-used account(s).");
        if ($removed > 0) {
            Log::info('Pruned never-verified, never-used accounts', ['count' => $removed]);
        }

        return self::SUCCESS;
    }
}
