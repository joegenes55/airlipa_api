# AirLipa API

Laravel backend for the AirLipa mobile app (`joegenes55/airlipa_app`). It now backs every
money and account flow the app draws: sign-up and recovery, wallet movements, **Protected
Payments** (the app's "Escrow" screens), server-side identity review, the notification feed,
security settings, saved beneficiaries, and support messages.

Protected Payments used to live entirely in the app's in-memory engine. They are now durable:
the agreement, its version, its audit trail, its double-entry journals and its deadlines are
server state, and every command is authorised against the bound party.

> **Sandbox boundary.** Wallet and protected-payment routes are simulations. They move rows in
> a sandbox ledger; they do not contact mobile-money operators, banks, billers or SMS providers,
> and they must not be used to represent a real payment. Those routes return HTTP 403 outside
> `local` and `testing`. **This API does not integrate with a financial institution and does not
> move real money.**

## Run locally

Requirements: PHP 8.3+, Composer, MySQL, and the dependencies in `vendor/`.

Configure `.env` with the MySQL host, database, and a dedicated database username. Set
`DB_PASSWORD` through the local secret store or deployment environment; do not commit
credentials. Use a migration account for schema changes and a least-privilege runtime account in
production. Configure `ACCOUNT_SECURITY_MAILER` to a delivery transport such as SMTP or SES and
supply its connection settings through the environment. Never use the `log` or `array` mailer
for account security codes; those transports do not deliver codes to users.

```powershell
php artisan migrate
php artisan schedule:work          # expires unpaid agreements every minute
php artisan serve --host 0.0.0.0 --port 8000
```

Registration sends an email verification code, and login refuses unverified accounts. In local
development the code lands in `storage/logs/laravel.log` unless a mailer is configured; to skip the
mail loop entirely run `php artisan airlipa:verify-email you@example.com` (local and testing only).

For local development `KYC_AUTO_VERIFY=true` marks submitted identities as verified immediately.
Leave it unset (the default) for anything that resembles production: submissions then stay
`PENDING` until an operations account reviews them.

The test suite uses an isolated in-memory SQLite database and does not require MySQL:

```powershell
php artisan test
```

The app's API URL is selected in `../src/api.ts`: Android emulator uses `10.0.2.2`, while iOS
simulator uses loopback. For a physical device, replace that host with the development computer's
LAN IP and keep both devices on the same trusted network. Do not expose this sandbox service to the
public internet.

## API

All paths are prefixed with `/api`. "Verified bearer token" means `Authorization: Bearer <token>`
from `POST /login` for an account whose email is verified. "Sandbox" means the route is disabled
outside `local`/`testing`.

### Account

| Method | Path | Auth | Purpose |
| --- | --- | --- | --- |
| POST | `/register` | No | Create an unverified account and send an email verification code |
| POST | `/verification/email/resend` | No | Request a replacement verification code |
| POST | `/verification/email/verify` | No | Verify an email with its one-time code |
| POST | `/login` | No | Sign in by email or Tanzanian phone; records a trusted device |
| POST | `/password/forgot` | No | Request a non-enumerating password recovery email |
| POST | `/password/reset` | No | Reset a password using its one-time email code |
| POST | `/logout` | Bearer token | Revoke the current token and trusted device |
| GET | `/dashboard` | Verified bearer token | Account, balance, recent transactions, identity and payment counts |
| PUT | `/profile` | Verified bearer token | Update name, email, and Tanzanian phone number |

### Identity, notifications and settings

| Method | Path | Auth | Purpose |
| --- | --- | --- | --- |
| GET | `/identity` | Verified bearer token | Current identity status and masked document number |
| POST | `/identity` | Verified bearer token | Submit identity details for review |
| PUT | `/identity/{user}/review` | Verified bearer token; operations | Approve or reject a submitted identity |
| GET | `/notifications` | Verified bearer token | Notification feed with unread count |
| POST | `/notifications/{notification}/read` | Verified bearer token | Mark one notification read |
| POST | `/notifications/read-all` | Verified bearer token | Mark every notification read |
| GET | `/preferences` | Verified bearer token | Language and notification categories |
| PUT | `/preferences` | Verified bearer token | Update language and notification categories |
| GET | `/security` | Verified bearer token | PIN state, biometrics, trusted devices |
| PUT | `/security/pin` | Verified bearer token | Set or change the 4-digit PIN |
| POST | `/security/pin/verify` | Verified bearer token | Check a PIN |
| PUT | `/security/biometrics` | Verified bearer token | Toggle biometric login |
| GET | `/security/devices` | Verified bearer token | Devices signed in to the account |
| DELETE | `/security/devices/{device}` | Verified bearer token | Sign a device out and revoke its token |
| GET | `/beneficiaries` | Verified bearer token | Saved payees |
| POST | `/beneficiaries` | Verified bearer token | Save a payee |
| DELETE | `/beneficiaries/{beneficiary}` | Verified bearer token | Remove a payee |
| GET | `/support/messages` | Verified bearer token | Support threads |
| POST | `/support/messages` | Verified bearer token | Send a support message |
| GET | `/catalog` | Verified bearer token | Closed sets: providers, banks, limits, fee policy, dispute reasons |
| GET | `/fees/quote?amount=` | Verified bearer token | Fee preview before a contract exists |

### Sandbox wallet

| Method | Path | Auth | Purpose |
| --- | --- | --- | --- |
| GET | `/transactions` | Verified bearer token; sandbox | Ledger entries, filterable by `kind`, `category`, `q` |
| GET | `/transactions/{transaction}` | Verified bearer token; sandbox | One entry, by `TX-000123` |
| POST | `/wallet/deposits` | Verified bearer token; sandbox | Record a simulated credit |
| POST | `/wallet/transfers` | Verified bearer token; sandbox | Record a simulated debit and server-calculated fee |
| POST | `/wallet/bills` | Verified bearer token; sandbox | Record a simulated bill or government debit and TZS 500 fee |

### Protected Payments

| Method | Path | Auth | Purpose |
| --- | --- | --- | --- |
| GET | `/protected-payments` | Verified bearer token; sandbox | Agreements where the caller is buyer or seller (`state`, `role`, `limit`) |
| POST | `/protected-payments` | Verified bearer token; sandbox | Create an agreement; the buyer signs at creation |
| GET | `/protected-payments/{reference}` | Verified bearer token; sandbox | Full agreement with timeline, actions and audit events |
| GET | `/protected-payments/{reference}/share` | Verified bearer token; sandbox | Deep link + safe outbound message |
| POST | `/protected-payments/{reference}/accept` | Verified bearer token; sandbox | The seller accepts the terms |
| POST | `/protected-payments/{reference}/fund` | Verified bearer token; sandbox | Buyer pays from their sandbox wallet into protection |
| POST | `/protected-payments/{reference}/dispatch` | Verified bearer token; sandbox | Seller marks the order dispatched |
| POST | `/protected-payments/{reference}/deliver` | Verified bearer token; sandbox | Seller records delivery with a courier reference |
| POST | `/protected-payments/{reference}/release` | Verified bearer token; sandbox | Buyer confirms and releases to the seller |
| POST | `/protected-payments/{reference}/decline` | Verified bearer token; sandbox | Seller declines; buyer is refunded in full |
| POST | `/protected-payments/{reference}/cancel` | Verified bearer token; sandbox | Cancel an unfunded agreement |
| POST | `/protected-payments/{reference}/dispute` | Verified bearer token; sandbox | Buyer freezes the money and opens a case |
| POST | `/protected-payments/{reference}/dispute/withdraw` | Verified bearer token; sandbox | Buyer withdraws the dispute; the agreement resumes |
| POST | `/protected-payments/{reference}/dispute/decision` | Operations; sandbox | Operations splits the frozen money and closes the case |

## Protected Payments in detail

**Lifecycle.** `DRAFT` (waiting for the seller) → `PAYMENT_PENDING` (both accepted, funding window
open) → `FUNDED_PROTECTED` → `FULFILMENT_IN_PROGRESS` → `AWAITING_ACCEPTANCE` → `SETTLED`.
`CANCELLED` and `EXPIRED` close unfunded agreements. `DISPUTE_FROZEN` freezes a funded agreement
until the buyer withdraws (it resumes exactly where it stopped) or operations decides.

**Who can act.** The buyer creates, funds, releases and disputes. The seller accepts, dispatches,
delivers and — before dispatch — may decline, which refunds the buyer. Nobody else can act; the
server checks the bound party on every command. Operations accounts can only review identities
and decide disputes.

**The other party needs an AirLipa account.** An agreement names the seller by email or phone; the
account must already exist and have a verified email. This replaces the app's share link that let
anyone holding it act, so every acceptance is attributable to a signed-in party. `GET .../share`
still returns a deep link and message for QR/WhatsApp/SMS, but the link grants nothing by itself.

**Money.** Funding debits the buyer's sandbox wallet. Release credits the seller's wallet and
credits platform revenue, partner revenue and tax payable. A decline or refund credits the buyer.
Dispute decisions split the frozen amount, charging fees only on the portion released to the
seller. Every movement posts a balanced double-entry journal (`LedgerService`); a `SETTLED`
agreement has no money left on `escrow:payable`.

**Fees.** Disclosed at creation and computed from the gross amount in integers: 300 bps platform,
200 bps partner, 100 bps tax (TZS 6,000 on a TZS 100,000 agreement; the seller receives
TZS 94,000). The policy version travels with the agreement.

**Concurrency.** Every command accepts `expected_version`. A mismatch returns `409 STALE_VERSION`
instead of overwriting a newer state. Commands are serialised with a row lock.

**Deadlines.** Both parties accepting opens a 24-hour funding window; expiry is enforced by
`airlipa:expire-protected-payments`, which `routes/console.php` schedules every minute. Delivery
opens a 7-day acceptance window for the buyer. Auto-release is deliberately not implemented
(pilot scope), so a missed window never moves money by itself.

**PIN.** Security PINs are stored hashed and can be verified with `POST /security/pin/verify`.
`release` accepts an optional `pin`; when supplied it must be correct. The sandbox does not
require one.

## Ledger and invariants

`journal_entries` + `journal_lines` are the record of what happened. Account codes:

* `wallet:control` — spendable customer balances (liability).
* `escrow:payable` — money protected for an agreement (liability).
* `provider:clearing`, `payout:clearing`, `biller:clearing` — simulated operator clearings (assets).
* `revenue:platform`, `revenue:partner`, `tax:payable` — fee and tax destinations.

Each entry must balance before it is written; an unbalanced journal throws rather than posting.
Wallet rows and journals change together inside one database transaction, with the wallet locked
for update.

## Operations

```powershell
php artisan airlipa:grant-operations ops@example.com   # identity review + dispute decisions
php artisan airlipa:grant-operations ops@example.com --revoke
php artisan airlipa:expire-protected-payments          # normally run by the scheduler
php artisan airlipa:verify-email you@example.com       # local sandbox: skip the email code
```

## Mobile integration

`docs/app-client/api.ts` is a drop-in replacement for the app's `src/api.ts`. It keeps the
existing calls working and adds the protected-payment, identity, notification, security,
beneficiary, catalog, support and transaction-detail calls with typed responses.

`docs/API.md` documents every request and response, including the `code` values returned by
rejections (`STALE_VERSION`, `INSUFFICIENT_FUNDS`, `IDENTITY_REQUIRED`, …).

### Changes the app needs

The backend now owns state the app kept in memory, so a few screens must read from the API instead:

1. **Registration** no longer returns a token. `registerAccount` resolves to `{ message }`; show a
   code screen backed by `verifyEmail` / `resendVerificationCode`, then sign in. `loginAccount` can
   reject with `403 email_not_verified`.
2. **Escrow screens** should render `ProtectedPayment` documents and call the command functions
   instead of the local reducer. Keep the app's labels: the badge text still comes from
   `state_label`.
3. **Identity, security, notifications, preferences, beneficiaries and support** screens should
   replace their local arrays with `fetchIdentity`, `fetchSecurity`, `fetchNotifications`,
   `fetchPreferences`, `fetchBeneficiaries` and `fetchSupportMessages`.
4. **Transactions** should come from `fetchTransactions`, which now includes `category` and the
   `received` kind.
5. The app still holds the token in memory; persisting it (for example in `AsyncStorage`) is
   optional and unchanged by this API.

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

You can also watch bite-sized lessons with real-world projects on [Laravel Learn](https://laravel.com/learn), where you will learn how to build a Laravel application from scratch while learning PHP fundamentals.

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
