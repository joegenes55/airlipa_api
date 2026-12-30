/**
 * Drop-in replacement for `airlipa_app/src/api.ts`.
 *
 * Every function the app already calls keeps its name and shape; the new calls at
 * the bottom back the flows that used to be local-only (protected payments,
 * identity review, notifications, security, beneficiaries, support, catalog).
 *
 * Sandbox boundary: wallet and protected-payment calls move simulated ledger
 * rows. They are not real payments.
 */

import { Platform } from 'react-native';

const API_BASE_URL =
  Platform.OS === 'android'
    ? 'http://10.0.2.2:8000/api'
    : 'http://127.0.0.1:8000/api';

export type ApiUser = {
  id: number;
  name: string;
  email: string;
  phone: string | null;
  date_of_birth?: string | null;
  locale?: string;
  biometrics_enabled?: boolean;
};

export type ApiTransaction = {
  id: string;
  title: string;
  detail: string;
  amount: number;
  fee: number;
  kind: 'sent' | 'received' | 'deposit' | 'bill';
  category?: 'top_up' | 'transfer' | 'bill' | 'government' | 'protected_payment';
  status: string;
  date: string;
  at: string;
};

export type ApiDashboard = {
  user: ApiUser;
  wallet: { balance: number; currency: 'TZS' };
  identity: { status: IdentityStatus; verified: boolean };
  notifications: { unread: number };
  protected_payments: { open: number; awaiting_you: number };
  transactions: ApiTransaction[];
};

export type AuthResult = ApiDashboard & { token: string };

export type WalletActionResult = {
  transaction: ApiTransaction;
  wallet: ApiDashboard['wallet'];
};

export type ApiErrorPayload = {
  message?: string;
  code?: string;
  errors?: Record<string, string[]>;
};

type HttpMethod = 'GET' | 'POST' | 'PUT' | 'DELETE';

async function request<T>(
  path: string,
  options: {
    method?: HttpMethod;
    token?: string;
    body?: unknown;
  } = {},
): Promise<T> {
  let response: Response;
  try {
    response = await fetch(`${API_BASE_URL}${path}`, {
      method: options.method ?? 'GET',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        ...(options.token ? { Authorization: `Bearer ${options.token}` } : {}),
      },
      ...(options.body !== undefined ? { body: JSON.stringify(options.body) } : {}),
    });
  } catch {
    throw new Error(
      `Could not reach the AirLipa API at ${API_BASE_URL}. Start the Laravel server and check the API URL for this device.`,
    );
  }

  let decoded: unknown;
  try {
    decoded = await response.json();
  } catch {
    throw new Error('The AirLipa API returned an invalid response.');
  }
  if (typeof decoded !== 'object' || decoded === null || Array.isArray(decoded)) {
    throw new Error('The AirLipa API returned an invalid response.');
  }
  const payload = decoded as ApiErrorPayload & Record<string, unknown>;

  if (!response.ok) {
    const errors = payload.errors;
    const firstValidationMessage =
      typeof errors === 'object' && errors !== null
        ? Object.values(errors).find(value => Array.isArray(value) && typeof value[0] === 'string')
        : undefined;
    const message = Array.isArray(firstValidationMessage)
      ? firstValidationMessage[0]
      : typeof payload.message === 'string'
        ? payload.message
        : 'The request could not be completed.';
    throw new Error(message);
  }

  return payload as T;
}

/* -------------------------------------------------------------------------- */
/* Account                                                                     */
/* -------------------------------------------------------------------------- */

export function registerAccount(input: {
  name: string;
  email: string;
  phone: string;
  password: string;
  password_confirmation: string;
}): Promise<{ message: string }> {
  return request<{ message: string }>('/register', { method: 'POST', body: input });
}

export function loginAccount(
  identifier: string,
  password: string,
  device?: { device_name?: string; platform?: 'android' | 'ios' | 'web' },
): Promise<AuthResult> {
  return request<AuthResult>('/login', {
    method: 'POST',
    body: { identifier, password, ...device },
  });
}

export function refreshDashboard(token: string): Promise<ApiDashboard> {
  return request<ApiDashboard>('/dashboard', { token });
}

export function updateProfile(
  token: string,
  input: { name: string; email: string; phone: string },
): Promise<{ user: ApiUser; verification_required: boolean }> {
  return request<{ user: ApiUser; verification_required: boolean }>('/profile', {
    method: 'PUT',
    token,
    body: input,
  });
}

export function logoutAccount(token: string): Promise<void> {
  return request<void>('/logout', { method: 'POST', token });
}

export function verifyEmail(input: { email: string; code: string }): Promise<{ message: string }> {
  return request<{ message: string }>('/verification/email/verify', {
    method: 'POST',
    body: input,
  });
}

export function resendVerificationCode(email: string): Promise<{ message: string }> {
  return request<{ message: string }>('/verification/email/resend', {
    method: 'POST',
    body: { email },
  });
}

export function requestPasswordReset(email: string): Promise<{ message: string }> {
  return request<{ message: string }>('/password/forgot', {
    method: 'POST',
    body: { email },
  });
}

export function resetPassword(input: {
  email: string;
  code: string;
  password: string;
  password_confirmation: string;
}): Promise<{ message: string }> {
  return request<{ message: string }>('/password/reset', { method: 'POST', body: input });
}

/* -------------------------------------------------------------------------- */
/* Wallet                                                                      */
/* -------------------------------------------------------------------------- */

export function createSandboxTransfer(
  token: string,
  input: {
    recipient: string;
    channel: 'mobile' | 'bank';
    provider: string;
    destination: string;
    amount: number;
  },
): Promise<WalletActionResult> {
  return request<WalletActionResult>('/wallet/transfers', {
    method: 'POST',
    token,
    body: input,
  });
}

export function createSandboxDeposit(
  token: string,
  input: { provider: string; destination: string; amount: number },
): Promise<WalletActionResult> {
  return request<WalletActionResult>('/wallet/deposits', {
    method: 'POST',
    token,
    body: input,
  });
}

export function createSandboxBillPayment(
  token: string,
  input: {
    provider: string;
    reference: string;
    amount: number;
    category?: 'bill' | 'government';
  },
): Promise<WalletActionResult> {
  return request<WalletActionResult>('/wallet/bills', {
    method: 'POST',
    token,
    body: input,
  });
}

export function fetchTransactions(
  token: string,
  filters: { kind?: string; category?: string; q?: string; limit?: number } = {},
): Promise<{ transactions: ApiTransaction[] }> {
  const query = new URLSearchParams();
  Object.entries(filters).forEach(([key, value]) => {
    if (value !== undefined && value !== '') {
      query.append(key, String(value));
    }
  });
  const suffix = query.toString() === '' ? '' : `?${query.toString()}`;

  return request<{ transactions: ApiTransaction[] }>(`/transactions${suffix}`, { token });
}

export function fetchTransaction(
  token: string,
  id: string,
): Promise<{ transaction: ApiTransaction }> {
  return request<{ transaction: ApiTransaction }>(`/transactions/${encodeURIComponent(id)}`, {
    token,
  });
}

/* -------------------------------------------------------------------------- */
/* Identity                                                                    */
/* -------------------------------------------------------------------------- */

export type IdentityStatus = 'UNSUBMITTED' | 'PENDING' | 'VERIFIED' | 'REJECTED';

export type ApiIdentity = {
  status: IdentityStatus;
  verified: boolean;
  can_submit: boolean;
  full_name?: string;
  date_of_birth?: string | null;
  document_type?: string;
  document_reference?: string | null;
  national_id_masked?: string;
  submitted_at?: string | null;
  reviewed_at?: string | null;
  rejection_reason?: string | null;
};

export function fetchIdentity(token: string): Promise<{ identity: ApiIdentity }> {
  return request<{ identity: ApiIdentity }>('/identity', { token });
}

export function submitIdentity(
  token: string,
  input: {
    full_name: string;
    national_id: string;
    date_of_birth: string;
    document_type: 'NATIONAL_ID' | 'PASSPORT' | 'DRIVER_LICENSE' | 'VOTER_ID';
    document_reference?: string;
  },
): Promise<{ identity: ApiIdentity }> {
  return request<{ identity: ApiIdentity }>('/identity', { method: 'POST', token, body: input });
}

/* -------------------------------------------------------------------------- */
/* Notifications and preferences                                               */
/* -------------------------------------------------------------------------- */

export type ApiNotification = {
  id: number;
  type: 'payment' | 'security' | 'account' | 'offer';
  title: string;
  body: string;
  icon: string | null;
  data: Record<string, unknown> | null;
  read: boolean;
  read_at: string | null;
  at: string;
  date: string;
};

export function fetchNotifications(
  token: string,
  options: { unread?: boolean; limit?: number } = {},
): Promise<{ notifications: ApiNotification[]; unread: number }> {
  const query = new URLSearchParams();
  if (options.unread) {
    query.append('unread', '1');
  }
  if (options.limit !== undefined) {
    query.append('limit', String(options.limit));
  }
  const suffix = query.toString() === '' ? '' : `?${query.toString()}`;

  return request<{ notifications: ApiNotification[]; unread: number }>(
    `/notifications${suffix}`,
    { token },
  );
}

export function markNotificationRead(
  token: string,
  id: number,
): Promise<{ notification: ApiNotification; unread: number }> {
  return request<{ notification: ApiNotification; unread: number }>(
    `/notifications/${id}/read`,
    { method: 'POST', token },
  );
}

export function markAllNotificationsRead(token: string): Promise<{ unread: number }> {
  return request<{ unread: number }>('/notifications/read-all', { method: 'POST', token });
}

export type ApiPreferences = {
  locale: 'en' | 'sw';
  available_locales: string[];
  notification_preferences: {
    payments: boolean;
    security: boolean;
    offers: boolean;
  };
};

export function fetchPreferences(token: string): Promise<{ preferences: ApiPreferences }> {
  return request<{ preferences: ApiPreferences }>('/preferences', { token });
}

export function updatePreferences(
  token: string,
  input: {
    locale?: 'en' | 'sw';
    notification_preferences?: Partial<ApiPreferences['notification_preferences']>;
  },
): Promise<{ preferences: ApiPreferences }> {
  return request<{ preferences: ApiPreferences }>('/preferences', {
    method: 'PUT',
    token,
    body: input,
  });
}

/* -------------------------------------------------------------------------- */
/* Security                                                                    */
/* -------------------------------------------------------------------------- */

export type ApiTrustedDevice = {
  id: number;
  name: string;
  platform: string;
  current: boolean;
  last_active_at: string;
  last_active: string;
};

export type ApiSecurity = {
  pin_set: boolean;
  biometrics_enabled: boolean;
  devices: ApiTrustedDevice[];
};

export function fetchSecurity(token: string): Promise<{ security: ApiSecurity }> {
  return request<{ security: ApiSecurity }>('/security', { token });
}

export function updatePin(
  token: string,
  input: { current_pin?: string; pin: string; pin_confirmation: string },
): Promise<{ security: { pin_set: boolean } }> {
  return request<{ security: { pin_set: boolean } }>('/security/pin', {
    method: 'PUT',
    token,
    body: input,
  });
}

export function verifyPin(token: string, pin: string): Promise<{ valid: boolean }> {
  return request<{ valid: boolean }>('/security/pin/verify', {
    method: 'POST',
    token,
    body: { pin },
  });
}

export function setBiometrics(
  token: string,
  enabled: boolean,
): Promise<{ security: { biometrics_enabled: boolean } }> {
  return request<{ security: { biometrics_enabled: boolean } }>('/security/biometrics', {
    method: 'PUT',
    token,
    body: { enabled },
  });
}

export function fetchDevices(token: string): Promise<{ devices: ApiTrustedDevice[] }> {
  return request<{ devices: ApiTrustedDevice[] }>('/security/devices', { token });
}

export function revokeDevice(token: string, deviceId: number): Promise<{ message: string }> {
  return request<{ message: string }>(`/security/devices/${deviceId}`, {
    method: 'DELETE',
    token,
  });
}

/* -------------------------------------------------------------------------- */
/* Beneficiaries, catalog and support                                          */
/* -------------------------------------------------------------------------- */

export type ApiBeneficiary = {
  id: number;
  name: string;
  channel: 'mobile' | 'bank';
  provider: string;
  destination: string;
  detail: string;
};

export function fetchBeneficiaries(token: string): Promise<{ beneficiaries: ApiBeneficiary[] }> {
  return request<{ beneficiaries: ApiBeneficiary[] }>('/beneficiaries', { token });
}

export function addBeneficiary(
  token: string,
  input: { name: string; channel: 'mobile' | 'bank'; provider: string; destination: string },
): Promise<{ beneficiary: ApiBeneficiary }> {
  return request<{ beneficiary: ApiBeneficiary }>('/beneficiaries', {
    method: 'POST',
    token,
    body: input,
  });
}

export function removeBeneficiary(token: string, id: number): Promise<{ message: string }> {
  return request<{ message: string }>(`/beneficiaries/${id}`, { method: 'DELETE', token });
}

export type ApiCatalog = {
  currency: 'TZS';
  deposit_providers: Array<{ key: string; name: string }>;
  banks: Array<{ key: string; name: string; short: string }>;
  bill_providers: Array<{ key: string; name: string; detail: string }>;
  government_services: Array<{ key: string; name: string }>;
  transfer_limits: { min: number; max: number };
  protected_payment: {
    min_amount: number;
    max_amount: number;
    fee_policy: { version: string; platform_fee_bps: number; partner_fee_bps: number; tax_bps: number };
    dispute_reasons: Array<{ code: string; label: string }>;
    states: string[];
  };
  identity: { document_types: string[] };
  locales: string[];
};

export function fetchCatalog(token: string): Promise<{ catalog: ApiCatalog }> {
  return request<{ catalog: ApiCatalog }>('/catalog', { token });
}

export type ApiFeeQuote = {
  platform_fee: number;
  partner_fee: number;
  tax: number;
  seller_amount: number;
  fee_policy: { version: string; platform_fee_bps: number; partner_fee_bps: number; tax_bps: number };
};

export function quoteProtectedPaymentFees(
  token: string,
  amount: number,
): Promise<{ fees: ApiFeeQuote }> {
  return request<{ fees: ApiFeeQuote }>(`/fees/quote?amount=${encodeURIComponent(String(amount))}`, {
    token,
  });
}

export type ApiSupportMessage = {
  id: number;
  subject: string;
  message: string;
  status: string;
  at: string | null;
};

export function fetchSupportMessages(token: string): Promise<{ messages: ApiSupportMessage[] }> {
  return request<{ messages: ApiSupportMessage[] }>('/support/messages', { token });
}

export function sendSupportMessage(
  token: string,
  input: { subject: string; message: string },
): Promise<{ message: ApiSupportMessage; confirmation: string }> {
  return request<{ message: ApiSupportMessage; confirmation: string }>('/support/messages', {
    method: 'POST',
    token,
    body: input,
  });
}

/* -------------------------------------------------------------------------- */
/* Protected Payments                                                          */
/* -------------------------------------------------------------------------- */

export type ProtectedPaymentState =
  | 'DRAFT'
  | 'PAYMENT_PENDING'
  | 'FUNDED_PROTECTED'
  | 'FULFILMENT_IN_PROGRESS'
  | 'AWAITING_ACCEPTANCE'
  | 'DISPUTE_FROZEN'
  | 'OUTCOME_COMMITTED'
  | 'EXECUTION_PENDING'
  | 'EXECUTION_EXCEPTION'
  | 'FUNDING_EXCEPTION'
  | 'SETTLED'
  | 'CANCELLED'
  | 'EXPIRED';

export type ProtectedPaymentTimelineStep = {
  key: 'created' | 'accepted' | 'funded' | 'dispatched' | 'delivered' | 'released';
  label: string;
  detail: string;
  status: 'done' | 'current' | 'todo';
};

export type ProtectedPaymentActions = {
  can_accept: boolean;
  can_fund: boolean;
  can_dispatch: boolean;
  can_deliver: boolean;
  can_release: boolean;
  can_dispute: boolean;
  can_withdraw_dispute: boolean;
  can_decline: boolean;
  can_cancel: boolean;
  can_decide_dispute: boolean;
  can_share: boolean;
};

export type ProtectedPaymentDispute = {
  reference: string | null;
  reason_code: string | null;
  description: string;
  amount: number;
  state: 'OPEN' | 'INVESTIGATING' | 'DECIDED' | 'WITHDRAWN' | string;
  evidence_refs: string[];
  decision: {
    seller_amount: number;
    buyer_amount: number;
    seller_net: number;
    platform_fee: number;
    partner_fee: number;
    tax: number;
    reason: string;
    decided_at: string;
  } | null;
  opened_at: string | null;
  withdrawn_at: string | null;
};

export type ProtectedPayment = {
  id: string;
  reference: string;
  title: string;
  description: string | null;
  state: ProtectedPaymentState;
  state_label: string;
  status_line: string;
  version: number;
  role: 'BUYER' | 'SELLER' | 'OPS' | 'VIEWER';
  currency: 'TZS';
  amount: number;
  fees: { platform: number; partner: number; tax: number; total: number; seller_receives: number };
  fee_policy: ApiFeeQuote['fee_policy'];
  allocations: { held: number; released: number; refunded: number };
  buyer: { id: number; name: string };
  seller: { id: number; name: string };
  counterparty: { id: number; name: string };
  accepted: { buyer: boolean; seller: boolean };
  dispute: ProtectedPaymentDispute | null;
  courier_reference: string | null;
  outcome_type: string | null;
  timeline: ProtectedPaymentTimelineStep[];
  actions: ProtectedPaymentActions;
  funding_deadline: string | null;
  acceptance_deadline: string | null;
  created_at: string;
  updated_at: string;
  funded_at: string | null;
  delivered_at: string | null;
  settled_at: string | null;
  share: { deep_link: string; message: string };
  events?: Array<{
    id: number;
    action: string;
    actor_role: string;
    actor: string | null;
    from_state: string;
    to_state: string;
    message: string | null;
    metadata: Record<string, unknown> | null;
    at: string;
  }>;
};

type CommandOptions = { expected_version?: number };

export function listProtectedPayments(
  token: string,
  filters: { state?: ProtectedPaymentState; role?: 'buyer' | 'seller' | 'all'; limit?: number } = {},
): Promise<{ protected_payments: ProtectedPayment[] }> {
  const query = new URLSearchParams();
  if (filters.state) {
    query.append('state', filters.state);
  }
  if (filters.role) {
    query.append('role', filters.role);
  }
  if (filters.limit !== undefined) {
    query.append('limit', String(filters.limit));
  }
  const suffix = query.toString() === '' ? '' : `?${query.toString()}`;

  return request<{ protected_payments: ProtectedPayment[] }>(`/protected-payments${suffix}`, {
    token,
  });
}

export function createProtectedPayment(
  token: string,
  input: {
    title: string;
    description?: string;
    amount: number;
    seller_email?: string;
    seller_phone?: string;
  },
): Promise<{ protected_payment: ProtectedPayment }> {
  return request<{ protected_payment: ProtectedPayment }>('/protected-payments', {
    method: 'POST',
    token,
    body: input,
  });
}

export function fetchProtectedPayment(
  token: string,
  reference: string,
): Promise<{ protected_payment: ProtectedPayment }> {
  return request<{ protected_payment: ProtectedPayment }>(
    `/protected-payments/${encodeURIComponent(reference)}`,
    { token },
  );
}

export function fetchProtectedPaymentShare(
  token: string,
  reference: string,
): Promise<{ share: { deep_link: string; message: string } }> {
  return request<{ share: { deep_link: string; message: string } }>(
    `/protected-payments/${encodeURIComponent(reference)}/share`,
    { token },
  );
}

function protectedPaymentCommand(
  token: string,
  reference: string,
  action: string,
  body: Record<string, unknown> = {},
): Promise<{ message: string; protected_payment: ProtectedPayment }> {
  return request<{ message: string; protected_payment: ProtectedPayment }>(
    `/protected-payments/${encodeURIComponent(reference)}/${action}`,
    { method: 'POST', token, body },
  );
}

export function acceptProtectedPayment(
  token: string,
  reference: string,
  options: CommandOptions & { channel?: 'APP' | 'USSD' | 'WEB' | 'ASSISTED'; language?: 'en' | 'sw' } = {},
) {
  return protectedPaymentCommand(token, reference, 'accept', options);
}

export function fundProtectedPayment(
  token: string,
  reference: string,
  options: CommandOptions = {},
) {
  return protectedPaymentCommand(token, reference, 'fund', options);
}

export function dispatchProtectedPayment(
  token: string,
  reference: string,
  options: CommandOptions & { courier_reference?: string } = {},
) {
  return protectedPaymentCommand(token, reference, 'dispatch', options);
}

export function deliverProtectedPayment(
  token: string,
  reference: string,
  options: CommandOptions & { courier_reference?: string } = {},
) {
  return protectedPaymentCommand(token, reference, 'deliver', options);
}

export function releaseProtectedPayment(
  token: string,
  reference: string,
  options: CommandOptions & { reason?: string; pin?: string } = {},
) {
  return protectedPaymentCommand(token, reference, 'release', options);
}

export function declineProtectedPayment(
  token: string,
  reference: string,
  options: CommandOptions = {},
) {
  return protectedPaymentCommand(token, reference, 'decline', options);
}

export function cancelProtectedPayment(
  token: string,
  reference: string,
  options: CommandOptions = {},
) {
  return protectedPaymentCommand(token, reference, 'cancel', options);
}

export function openProtectedPaymentDispute(
  token: string,
  reference: string,
  input: CommandOptions & {
    reason_code: 'NOT_AS_DESCRIBED' | 'NEVER_ARRIVED' | 'DAMAGED' | 'WRONG_ITEM' | 'OTHER';
    description?: string;
    amount?: number;
    evidence_refs?: string[];
  },
) {
  return protectedPaymentCommand(token, reference, 'dispute', input);
}

export function withdrawProtectedPaymentDispute(
  token: string,
  reference: string,
  options: CommandOptions = {},
) {
  return protectedPaymentCommand(token, reference, 'dispute/withdraw', options);
}

export function decideProtectedPaymentDispute(
  token: string,
  reference: string,
  input: CommandOptions & { seller_amount: number; buyer_amount: number; reason?: string },
) {
  return protectedPaymentCommand(token, reference, 'dispute/decision', input);
}

export { API_BASE_URL };
