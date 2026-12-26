<?php

namespace App\Console\Commands;

use App\Jobs\RefreshProfile;
use App\Models\Account;
use Illuminate\Console\Command;

class RefreshAccount extends Command
{
    protected $signature = 'profiles:refresh {accountId}';

    protected $description = 'Queue a profile refresh for an account';

    public function handle(): int
    {
        $account = Account::find($this->argument('accountId'));

        if (! $account) {
            $this->error('Account not found.');

            return self::FAILURE;
        }

        RefreshProfile::dispatch($account->id);

        $this->info("Refresh queued for {$account->username}.");

        return self::SUCCESS;
    }
}
