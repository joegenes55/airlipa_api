<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * Sandbox convenience: mark an account's email verified without a mailer.
 *
 * The app's onboarding cannot pass the login gate until the email is verified,
 * and local development usually has no delivery transport. This command is the
 * local equivalent of clicking the link; it is not a production workflow.
 */
class VerifyEmail extends Command
{
    protected $signature = 'airlipa:verify-email {email}';

    protected $description = 'Mark a local sandbox account email as verified';

    public function handle(): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('This command only runs in local or testing environments.');

            return self::FAILURE;
        }

        $email = strtolower(trim((string) $this->argument('email')));

        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $this->error("No account exists for {$email}.");

            return self::FAILURE;
        }

        if ($user->email_verified_at !== null) {
            $this->info("{$email} is already verified.");

            return self::SUCCESS;
        }

        $user->forceFill(['email_verified_at' => now()])->save();

        $this->info("{$email} is verified. Sign in with the app.");

        return self::SUCCESS;
    }
}
