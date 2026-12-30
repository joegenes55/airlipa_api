<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class GrantOperations extends Command
{
    protected $signature = 'airlipa:grant-operations {email : Email address of the account} {--revoke : Remove operations access instead}';

    protected $description = 'Grant or revoke operations access (identity review and dispute decisions)';

    public function handle(): int
    {
        $user = User::query()->where('email', strtolower(trim((string) $this->argument('email'))))->first();

        if ($user === null) {
            $this->error('No account uses that email address.');

            return self::FAILURE;
        }

        $granted = ! $this->option('revoke');

        $user->forceFill(['is_operations' => $granted])->save();

        $this->info(sprintf(
            'Operations access %s for %s.',
            $granted ? 'granted' : 'revoked',
            $user->email,
        ));

        return self::SUCCESS;
    }
}
