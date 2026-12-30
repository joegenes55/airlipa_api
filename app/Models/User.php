<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable([
    'name',
    'email',
    'phone',
    'password',
    'date_of_birth',
    'locale',
    'notification_preferences',
    'biometrics_enabled',
    'last_active_at',
])]
#[Hidden(['password', 'remember_token', 'pin_hash'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    public const LOCALES = ['en', 'sw'];

    public function wallet(): HasOne
    {
        return $this->hasOne(Wallet::class);
    }

    public function identityVerification(): HasOne
    {
        return $this->hasOne(IdentityVerification::class);
    }

    public function beneficiaries(): HasMany
    {
        return $this->hasMany(Beneficiary::class);
    }

    public function appNotifications(): HasMany
    {
        return $this->hasMany(AppNotification::class);
    }

    public function trustedDevices(): HasMany
    {
        return $this->hasMany(TrustedDevice::class);
    }

    public function supportMessages(): HasMany
    {
        return $this->hasMany(SupportMessage::class);
    }

    public function purchases(): HasMany
    {
        return $this->hasMany(ProtectedPayment::class, 'buyer_id');
    }

    public function sales(): HasMany
    {
        return $this->hasMany(ProtectedPayment::class, 'seller_id');
    }

    /**
     * Identity review is authoritative on the server; the client's local placeholder is not.
     */
    public function identityIsVerified(): bool
    {
        return $this->identityVerification()
            ->where('status', IdentityVerification::VERIFIED)
            ->exists();
    }

    public function identityStatus(): string
    {
        return $this->identityVerification()->first()?->status ?? IdentityVerification::UNSUBMITTED;
    }

    /**
     * Notification preferences are opt-out per category, stored as JSON on the account.
     */
    public function wantsNotification(string $category): bool
    {
        $preferences = $this->notification_preferences ?? [];
        $defaults = ['payments' => true, 'security' => true, 'offers' => false];

        return (bool) ($preferences[$category] ?? $defaults[$category] ?? true);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'date_of_birth' => 'date',
            'notification_preferences' => 'array',
            'biometrics_enabled' => 'boolean',
            'is_operations' => 'boolean',
            'last_active_at' => 'datetime',
        ];
    }
}
