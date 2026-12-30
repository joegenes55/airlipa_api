# AirLipa API

This Laravel service backs the mobile account flows and simulated wallet-ledger entries. Email
verification and password recovery require a configured delivery transport. Wallet transaction
routes remain sandbox-only and are disabled unless `APP_ENV` is `local` or `testing`; they return
HTTP 403 in other environments. **This API does not integrate with a financial institution or move
real money.**

## Run locally

Requirements: PHP 8.3+, Composer, MySQL, and the dependencies in `vendor/`.

Configure `.env` with the MySQL host, database, and a dedicated database username. Set
`DB_PASSWORD` through the local secret store or deployment environment; do not commit credentials.
Use a migration account for schema changes and a least-privilege runtime account in production.
Configure `ACCOUNT_SECURITY_MAILER` to a delivery transport such as SMTP or SES and supply its
connection settings through the environment. Never use the `log` or `array` mailer for account
security codes; those transports do not deliver codes to users.

```powershell
php artisan migrate
php artisan serve --host 0.0.0.0 --port 8000
```

The test suite uses an isolated in-memory SQLite database and does not require MySQL.

The app's API URL is selected in `../src/api.ts`: Android emulator uses `10.0.2.2`, while iOS
simulator uses loopback. For a physical device, replace that host with the development computer's
LAN IP and keep both devices on the same trusted network. Do not expose this sandbox service to the
public internet.

Create an account in the app and verify its email with the six-digit code sent through the configured
security mailer. Codes are stored hashed, expire after 10 minutes, are single-use, and allow at most
five guesses; sends are rate-limited per account. Login and protected API access are blocked until
email verification completes. Password reset requests use non-enumerating responses, and a
successful reset revokes existing access tokens.

Email changes on an authenticated profile revoke current tokens and require verification of the new
address. SMS verification and recovery are unavailable until an SMS provider is selected and
configured. Identity/KYC review remains a client-side placeholder and is not authoritative.

Sandbox wallet actions start with a zero balance and only change a simulated ledger; they do not
contact operators, billers, or banks. They must not be used to hold, transfer, or represent real
funds.

## API

All paths are prefixed with `/api`.

| Method | Path | Auth | Purpose |
| --- | --- | --- | --- |
| POST | `/register` | No | Create an unverified account and send an email verification code |
| POST | `/verification/email/resend` | No | Request a replacement verification code |
| POST | `/verification/email/verify` | No | Verify an email with its one-time code |
| POST | `/login` | No | Sign in by email or Tanzanian phone number after email verification |
| POST | `/password/forgot` | No | Request a non-enumerating password recovery email |
| POST | `/password/reset` | No | Reset a password using its one-time email code |
| GET | `/dashboard` | Verified bearer token | Return account, TZS balance, and recent transactions |
| PUT | `/profile` | Verified bearer token | Update name, email, and Tanzanian phone number |
| POST | `/logout` | Bearer token | Revoke the current Sanctum token |
| GET | `/transactions` | Verified bearer token; sandbox | Return recent simulated wallet ledger entries |
| POST | `/wallet/deposits` | Verified bearer token; sandbox | Record a simulated credit |
| POST | `/wallet/transfers` | Verified bearer token; sandbox | Record a simulated debit and server-calculated fee |
| POST | `/wallet/bills` | Verified bearer token; sandbox | Record a simulated bill debit and TZS 500 fee |

Wallet changes and ledger entries are committed in one database transaction. Spending is rejected
when the available sandbox balance cannot cover the amount and fee. Sandbox transaction status is
`Simulated`; it is not evidence that an external payment was made.

The mobile app's protected-payment engine is currently an in-memory client module and has no
backend endpoint or durable server-side state. Account identity/KYC review and SMS delivery are
also not implemented. Do not treat those UI flows or local simulator results as authoritative
production transactions; they require explicit provider and operational requirements.

Run the backend tests with:

```powershell
php artisan test
```

---

<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

In addition, [Laracasts](https://laracasts.com) contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

You can also watch bite-sized lessons with real-world projects on [Laravel Learn](https://laravel.com/learn), where you will be guided through building a Laravel application from scratch while learning PHP fundamentals.

## Agentic Development

Laravel's predictable structure and conventions make it ideal for AI coding agents like Claude Code, Cursor, and GitHub Copilot. Install [Laravel Boost](https://laravel.com/docs/ai) to supercharge your AI workflow:

```bash
composer require laravel/boost --dev

php artisan boost:install
```

Boost provides your agent 15+ tools and skills that help agents build Laravel applications while following best practices.

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
