<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Support\Reproduction\BrokenProfileHandler;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ReproduceBrokenHandler extends Command
{
    protected $signature = 'profiles:reproduce-bug';

    protected $description = 'Demonstrate the incorrect likes extraction';

    public function handle(): int
    {
        DB::beginTransaction();

        try {
            $account = Account::create([
                'external_id' => 'repro-'.Str::uuid(),
                'username' => 'fixture-user',
            ]);
            $profile = $account->profiles()->create([
                'payload' => ['username' => 'fixture-user', 'likes' => 120000, 'revision' => 10],
                'revision' => 10,
            ]);
            $handler = new BrokenProfileHandler;
            $cases = [
                ['Nested HTTP 200', ['profile' => ['likes' => 121000], 'revision' => 11], 200],
                ['HTTP 429 without Retry-After', ['body' => ''], 429],
                ['HTTP 500 empty body', ['body' => ''], 500],
            ];
            $rows = [];

            foreach ($cases as [$name, $response, $status]) {
                $profile->update([
                    'payload' => ['username' => 'fixture-user', 'likes' => 120000, 'revision' => 10],
                    'revision' => 10,
                ]);
                $attempt = $handler->handle($profile, $response, $status);
                $rows[] = [
                    $name,
                    120000,
                    $profile->fresh()->payload['likes'],
                    $attempt->status,
                ];
            }

            $this->error('Broken handler reproduction (database writes are rolled back):');
            $this->table(['Case', 'Stored likes before', 'Stored likes after', 'Recorded outcome'], $rows);
        } finally {
            DB::rollBack();
        }

        $this->newLine();
        $this->warn('The legacy regression test is intentionally failing in isolation:');
        $this->line('php artisan test tests/Reproductions/BrokenProfileHandlerTest.php --compact');
        $this->info('The fixed application behavior is covered by the passing Feature/RefreshProfileTest.php suite.');

        return self::SUCCESS;
    }
}
