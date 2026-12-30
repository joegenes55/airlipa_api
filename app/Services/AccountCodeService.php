<?php

namespace App\Services;

use App\Models\AccountChallenge;
use App\Models\User;
use App\Notifications\AccountCodeNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class AccountCodeService
{
    public const EMAIL_VERIFICATION = 'email_verification';

    public const PASSWORD_RESET = 'password_reset';

    private const CODE_LIFETIME_MINUTES = 10;

    private const MAX_ATTEMPTS = 5;

    private const SEND_LIMIT = 3;

    private const SEND_WINDOW_SECONDS = 600;

    public function issue(User $user, string $purpose): void
    {
        $key = "account-code:{$user->id}:{$purpose}";

        if (RateLimiter::tooManyAttempts($key, self::SEND_LIMIT)) {
            return;
        }

        RateLimiter::hit($key, self::SEND_WINDOW_SECONDS);
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        DB::transaction(function () use ($user, $purpose, $code): void {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            AccountChallenge::query()
                ->where('user_id', $user->id)
                ->where('purpose', $purpose)
                ->whereNull('consumed_at')
                ->update(['consumed_at' => now()]);

            AccountChallenge::query()->create([
                'user_id' => $user->id,
                'purpose' => $purpose,
                'code_hash' => Hash::make($code),
                'attempts' => 0,
                'expires_at' => now()->addMinutes(self::CODE_LIFETIME_MINUTES),
            ]);
        });

        $mailer = (string) config('mail.security_mailer', 'smtp');
        if (in_array($mailer, ['log', 'array'], true)) {
            throw new \LogicException('Account security mail must use a delivery transport.');
        }

        try {
            $user->notify(new AccountCodeNotification($code, $purpose, $mailer));
        } catch (TransportExceptionInterface $exception) {
            Log::error('Account security email delivery failed.', [
                'purpose' => $purpose,
                'exception_class' => $exception::class,
            ]);
        }
    }

    public function consume(User $user, string $purpose, string $code): bool
    {
        return DB::transaction(function () use ($user, $purpose, $code): bool {
            $challenge = AccountChallenge::query()
                ->where('user_id', $user->id)
                ->where('purpose', $purpose)
                ->whereNull('consumed_at')
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if (
                $challenge === null
                || $challenge->expires_at->isPast()
                || $challenge->attempts >= self::MAX_ATTEMPTS
            ) {
                return false;
            }

            if (! Hash::check($code, $challenge->code_hash)) {
                $challenge->increment('attempts');

                return false;
            }

            $challenge->update(['consumed_at' => now()]);

            if ($purpose === self::EMAIL_VERIFICATION) {
                $user->forceFill(['email_verified_at' => now()])->save();
            }

            return true;
        });
    }
}
