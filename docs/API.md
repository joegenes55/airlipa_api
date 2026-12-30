# AirLipa API reference

Base URL: `http://<host>:8000/api` — JSON in, JSON out. Send `Accept: application/json`
and, for authenticated routes, `Authorization: Bearer <token>`.

Errors use a stable shape:

```json
{
  "message": "This agreement changed since you loaded it. Refresh and try again.",
  "code": "STALE_VERSION",
  "errors": { "expected_version": ["..."] }
}
```

`errors` is present only when a specific field caused the rejection. Validation failures use
Laravel's usual `422` body with `errors` keyed by field and no `code`.

Rejection codes the app can branch on:

| Code | Status | Meaning |
| --- | --- | --- |
| `email_not_verified` | 403 | The account must verify its email first |
| `IDENTITY_REQUIRED` | 422 | Identity review is required before this action |
| `IDENTITY_ALREADY_VERIFIED` | 409 | A verified identity cannot be submitted again |
| `UNAUTHORIZED_ACTOR` | 403 | The caller is not a party (or not operations) |
| `STATE_CONFLICT` | 409 | The agreement is not in a state that allows this command |
| `STALE_VERSION` | 409 | `expected_version` no longer matches |
| `INSUFFICIENT_FUNDS` | 422 | The sandbox wallet cannot cover amount + fee |
| `AMOUNT_OUT_OF_RANGE` | 422 | Outside the protected-payment limits |
| `AMOUNT_MISMATCH` | 422 | A dispute or decision does not add up |
| `SELLER_NOT_FOUND` | 422 | No AirLipa account matches the seller details |
| `SELLER_NOT_VERIFIED` | 422 | The seller has not verified their email |
| `SELLER_REQUIRED` | 422 | Neither seller email nor phone was sent |
| `SAME_PARTY` | 422 | Buyer and seller are the same account |
| `EVIDENCE_REQUIRED` | 422 | Delivery needs a courier reference |
| `INVALID_PIN` | 422 | The PIN is wrong |
| `FUNDING_WINDOW_CLOSED` | 409 | The 24-hour funding window has closed |
| `TOO_MANY_OPEN_AGREEMENTS` | 422 | The buyer's open-agreement limit is reached |
| `ACTIVE_DISPUTE` | 409 | A dispute blocks this command |
| `POLICY_NOT_SATISFIED` | 422 | A policy rule rejected the command (e.g. bad dispute reason) |

---

## Account

### `POST /register`

```json
{
  "name": "Neema Joseph",
  "email": "neema@example.com",
  "phone": "+255754000111",
  "password": "password123",
  "password_confirmation": "password123"
}
```

`201` `{ "message": "If the address is eligible, an email verification code has been sent." }`

### `POST /login`

```json
{
  "identifier": "neema@example.com",
  "password": "password123",
  "device_name": "Neema Pixel 8",
  "platform": "android"
}
```

`device_name` and `platform` are optional; they feed `GET /security/devices`.

`200` returns the dashboard plus a token:

```json
{
  "token": "1|...",
  "user": {
    "id": 1, "name": "Neema Joseph", "email": "neema@example.com",
    "phone": "+255754000111", "date_of_birth": "1990-01-01",
    "locale": "en", "biometrics_enabled": false
  },
  "wallet": { "balance": 50000, "currency": "TZS" },
  "identity": { "status": "VERIFIED", "verified": true },
  "notifications": { "unread": 2 },
  "protected_payments": { "open": 1, "awaiting_you": 1 },
  "transactions": [ /* see GET /transactions */ ]
}
```

An unverified account gets `403 { "code": "email_not_verified" }`.

### `GET /dashboard`

Same document as login, without `token`.

### `POST /logout`

Revokes the current token and marks its trusted device revoked. `200`.

### `PUT /profile`

`{ name, email, phone }`. Changing the email revokes every token and returns
`202 { verification_required: true }` after sending a new code.

### Verification and recovery

* `POST /verification/email/resend` — `{ email }` → `202`, non-enumerating.
* `POST /verification/email/verify` — `{ email, code }` → `200`.
* `POST /password/forgot` — `{ email }` → `202`, non-enumerating.
* `POST /password/reset` — `{ email, code, password, password_confirmation }` → `200`; revokes tokens.

---

## Identity

### `GET /identity`

```json
{
  "identity": {
    "status": "PENDING",
    "verified": false,
    "can_submit": true,
    "full_name": "Neema Joseph",
    "date_of_birth": "1990-01-01",
    "document_type": "NATIONAL_ID",
    "document_reference": "NIDA-1234",
    "national_id_masked": "•••••••••••••••••••9012",
    "submitted_at": "2026-12-30T09:00:00+00:00",
    "reviewed_at": null,
    "rejection_reason": null
  }
}
```

Unsubmitted accounts return `{ "status": "UNSUBMITTED", "verified": false, "can_submit": true }`.

### `POST /identity`

```json
{
  "full_name": "Neema Joseph",
  "national_id": "19900101-12345-67890-12",
  "date_of_birth": "1990-01-01",
  "document_type": "NATIONAL_ID",
  "document_reference": "NIDA-1234"
}
```

`document_type` is one of `NATIONAL_ID`, `PASSPORT`, `DRIVER_LICENSE`, `VOTER_ID`. The national ID
is encrypted at rest and never returned in full. With `KYC_AUTO_VERIFY=true` the status is
`VERIFIED` immediately; otherwise `PENDING`. `201` with the identity document.

A verified identity cannot be submitted again (`409 IDENTITY_ALREADY_VERIFIED`). Rejected
identities can resubmit.

### `PUT /identity/{user}/review` (operations)

```json
{ "status": "REJECTED", "rejection_reason": "The photo is unreadable." }
```

`status` is `VERIFIED` or `REJECTED`; a rejection reason is required when rejecting.

---

## Notifications and preferences

### `GET /notifications?unread=1&limit=50`

```json
{
  "notifications": [
    {
      "id": 12,
      "type": "payment",
      "title": "Money is protected",
      "body": "TZS 100,000 is held for \"Refurbished laptop\".",
      "icon": "▣",
      "data": { "reference": "PP-...", "state": "FUNDED_PROTECTED" },
      "read": false,
      "read_at": null,
      "at": "2026-12-30T09:00:00+00:00",
      "date": "1 minute ago"
    }
  ],
  "unread": 1
}
```

* `POST /notifications/{notification}/read` → `{ notification, unread }`
* `POST /notifications/read-all` → `{ message, unread: 0 }`

### `GET /preferences` and `PUT /preferences`

```json
{
  "locale": "en",
  "available_locales": ["en", "sw"],
  "notification_preferences": {
    "payments": true,
    "security": true,
    "offers": false
  }
}
```

`PUT` accepts `locale` and/or `notification_preferences` (only those three keys). Omitted keys
keep their current value.

---

## Security

### `GET /security`

```json
{
  "security": {
    "pin_set": true,
    "biometrics_enabled": false,
    "devices": [
      {
        "id": 3,
        "name": "Neema Pixel 8",
        "platform": "android",
        "current": true,
        "last_active_at": "2026-12-30T09:00:00+00:00",
        "last_active": "just now"
      }
    ]
  }
}
```

* `PUT /security/pin` — `{ current_pin?, pin, pin_confirmation }`; `current_pin` is required once a PIN exists.
* `POST /security/pin/verify` — `{ pin }` → `{ valid: true }` or `422 INVALID_PIN`.
* `PUT /security/biometrics` — `{ enabled: true|false }`.
* `GET /security/devices` — `{ devices: [...] }`.
* `DELETE /security/devices/{device}` — revokes that device's token.

---

## Beneficiaries, catalog and support

### `GET|POST /beneficiaries`, `DELETE /beneficiaries/{beneficiary}`

```json
{
  "name": "Juma Ally",
  "channel": "mobile",
  "provider": "M-PESA",
  "destination": "0754 000 111"
}
```

Mobile destinations are normalised to `+255754000111`. Duplicates per channel are rejected with a
`destination` validation error. Responses use
`{ "beneficiary": { id, name, channel, provider, destination, detail } }` and
`{ "beneficiaries": [...] }`.

### `GET /catalog`

Closed sets: `deposit_providers`, `banks`, `bill_providers`, `government_services`,
`transfer_limits`, `protected_payment` (min/max, fee policy, dispute reasons, states),
`identity.document_types`, `locales`, `currency`.

### `GET /fees/quote?amount=100000`

```json
{
  "fees": {
    "platform_fee": 3000,
    "partner_fee": 2000,
    "tax": 1000,
    "seller_amount": 94000,
    "fee_policy": {
      "version": "FEE-POLICY-v3.1",
      "platform_fee_bps": 300,
      "partner_fee_bps": 200,
      "tax_bps": 100
    }
  }
}
```

### `GET|POST /support/messages`

`{ subject, message }` → `201 { message: <stored message>, confirmation }`. `GET` returns
`{ messages: [...] }`.

---

## Wallet

### `GET /transactions?kind=bill&category=government&q=TANESCO&limit=100`

Transaction object:

```json
{
  "id": "TX-000042",
  "title": "TANESCO - Electricity (LUKU)",
  "detail": "Sandbox bill payment · ••••6812",
  "amount": 20000,
  "fee": 500,
  "kind": "bill",
  "category": "government",
  "status": "Simulated",
  "date": "30 Dec 2026, 12:00",
  "at": "2026-12-30T09:00:00+00:00"
}
```

`kind` is `sent`, `received`, `deposit` or `bill`. `category` is `top_up`, `transfer`, `bill`,
`government` or `protected_payment`.

### `GET /transactions/{transaction}`

`transaction` is the public `TX-000042` id (a bare numeric id also works). Other accounts' entries
return `404`.

### `POST /wallet/deposits`

`{ provider, destination, amount }` → `201 { transaction, wallet }`.

### `POST /wallet/transfers`

`{ recipient, channel, provider, destination, amount }` where `channel` is `mobile` or `bank`.
Bank fee TZS 500; mobile fee is 1% of the amount, clamped to TZS 50–1,200.

### `POST /wallet/bills`

`{ provider, reference, amount, category? }` where `category` is `bill` (default) or
`government`. Fee TZS 500.

A movement the wallet cannot cover returns `422 INSUFFICIENT_FUNDS` and an `amount` error, and
writes nothing.

---

## Protected Payments

### Agreement object

Returned by create, show and every command as `{ "protected_payment": {...} }`; the list returns
`{ "protected_payments": [...] }`.

```json
{
  "id": "PP-4F7K-2Q",
  "reference": "PP-4F7K-2Q",
  "title": "Refurbished laptop",
  "description": "16GB / 512GB, inspected on delivery.",
  "state": "FUNDED_PROTECTED",
  "state_label": "MONEY IN ESCROW",
  "status_line": "TZS 100,000 is protected. Release it only when you receive the order.",
  "version": 3,
  "role": "BUYER",
  "currency": "TZS",
  "amount": 100000,
  "fees": {
    "platform": 3000,
    "partner": 2000,
    "tax": 1000,
    "total": 6000,
    "seller_receives": 94000
  },
  "fee_policy": { "version": "FEE-POLICY-v3.1", "platform_fee_bps": 300, "partner_fee_bps": 200, "tax_bps": 100 },
  "allocations": { "held": 100000, "released": 0, "refunded": 0 },
  "buyer": { "id": 1, "name": "Neema Joseph" },
  "seller": { "id": 2, "name": "Amina Juma" },
  "counterparty": { "id": 2, "name": "Amina Juma" },
  "accepted": { "buyer": true, "seller": true },
  "dispute": null,
  "courier_reference": "NMB-77821",
  "outcome_type": null,
  "timeline": [
    { "key": "created", "label": "Contract created", "detail": "30 Dec 2026", "status": "done" },
    { "key": "accepted", "label": "Amina Juma accepted", "detail": "Accepted from their AirLipa account", "status": "done" },
    { "key": "funded", "label": "Money in escrow", "detail": "TZS 100,000 held for you", "status": "done" },
    { "key": "dispatched", "label": "Order on its way", "detail": "", "status": "current" },
    { "key": "delivered", "label": "Delivered", "detail": "", "status": "todo" },
    { "key": "released", "label": "Money released to the seller", "detail": "", "status": "todo" }
  ],
  "actions": {
    "can_accept": false,
    "can_fund": false,
    "can_dispatch": false,
    "can_deliver": false,
    "can_release": false,
    "can_dispute": true,
    "can_withdraw_dispute": false,
    "can_decline": false,
    "can_cancel": false,
    "can_decide_dispute": false,
    "can_share": true
  },
  "funding_deadline": "2026-12-31T09:00:00+00:00",
  "acceptance_deadline": "2027-01-06T09:00:00+00:00",
  "created_at": "2026-12-30T09:00:00+00:00",
  "updated_at": "2026-12-30T09:05:00+00:00",
  "funded_at": "2026-12-30T09:05:00+00:00",
  "delivered_at": null,
  "settled_at": null,
  "share": {
    "deep_link": "airlipa://protected-payments/PP-4F7K-2Q",
    "message": "Protected payment PP-4F7K-2Q: \"Refurbished laptop\", TZS 100,000. Open AirLipa to review it. This message is not proof of payment."
  },
  "events": [
    {
      "id": 4,
      "action": "funded",
      "actor_role": "BUYER",
      "actor": "Neema Joseph",
      "from_state": "PAYMENT_PENDING",
      "to_state": "FUNDED_PROTECTED",
      "message": "Funding confirmed; money is held for this agreement.",
      "metadata": {},
      "at": "2026-12-30T09:05:00+00:00"
    }
  ]
}
```

`events` is included on show and after a command; the list omits it. `role` is the caller's role in
the agreement: `BUYER`, `SELLER`, `OPS` or `VIEWER`.

Timeline status: `done`, `current` or `todo`. The six steps are always present.

### `GET /protected-payments?state=&role=buyer|seller|all&limit=50`

Agreements where the caller is the buyer or seller, newest first.

### `POST /protected-payments`

```json
{
  "title": "Refurbished laptop",
  "description": "16GB / 512GB, inspected on delivery.",
  "amount": 100000,
  "seller_email": "amina@example.com"
}
```

`seller_phone` (+255…) can be sent instead of `seller_email`. The seller must already have an
account with a verified email, and the buyer's identity must be verified. Creating the agreement
records the buyer's acceptance and opens the share link but no funding window yet. `201`.

### Commands

All commands accept an optional `expected_version` (the `version` the caller last saw) and return
the updated agreement.

| Command | Body | From state | Result |
| --- | --- | --- | --- |
| `POST .../accept` | `channel?`, `language?` | `DRAFT` | `PAYMENT_PENDING` when both parties have accepted |
| `POST .../fund` | — | `PAYMENT_PENDING` | `FUNDED_PROTECTED`; debits buyer wallet |
| `POST .../dispatch` | `courier_reference?` | `FUNDED_PROTECTED` | `FULFILMENT_IN_PROGRESS` |
| `POST .../deliver` | `courier_reference?` | `FUNDED_PROTECTED`, `FULFILMENT_IN_PROGRESS` | `AWAITING_ACCEPTANCE` |
| `POST .../release` | `reason?`, `pin?` | `AWAITING_ACCEPTANCE` | `SETTLED`, seller paid |
| `POST .../decline` | — | `FUNDED_PROTECTED` | `SETTLED`, buyer refunded |
| `POST .../cancel` | — | `DRAFT`, `PAYMENT_PENDING` | `CANCELLED` |
| `POST .../dispute` | `reason_code`, `description?`, `amount?`, `evidence_refs?` | funded states | `DISPUTE_FROZEN` |
| `POST .../dispute/withdraw` | — | `DISPUTE_FROZEN` | resumes the previous state |
| `POST .../dispute/decision` | `seller_amount`, `buyer_amount`, `reason?` | `DISPUTE_FROZEN` (operations) | `SETTLED`, split payout |

`reason_code` is one of `NOT_AS_DESCRIBED`, `NEVER_ARRIVED`, `DAMAGED`, `WRONG_ITEM`, `OTHER`.
A dispute may cover at most the protected amount. A decision must add up to the frozen amount.

### `GET /protected-payments/{reference}/share`

```json
{
  "share": {
    "deep_link": "airlipa://protected-payments/PP-4F7K-2Q",
    "message": "Protected payment PP-4F7K-2Q: ... This message is not proof of payment."
  }
}
```

The link opens the agreement in the app; it is not a capability. The recipient must be signed in as
a party to read or act on it.

### States

`DRAFT`, `PAYMENT_PENDING`, `FUNDED_PROTECTED`, `FULFILMENT_IN_PROGRESS`, `AWAITING_ACCEPTANCE`,
`DISPUTE_FROZEN`, `OUTCOME_COMMITTED`, `EXECUTION_PENDING`, `EXECUTION_EXCEPTION`,
`FUNDING_EXCEPTION`, `SETTLED`, `CANCELLED`, `EXPIRED`.

`SETTLED` is terminal. `CANCELLED` and `EXPIRED` apply only before money is confirmed.
