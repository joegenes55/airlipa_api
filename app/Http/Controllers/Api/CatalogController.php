<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\IdentityVerification;
use App\Models\ProtectedPayment;
use App\Models\User;
use App\Services\ProtectedPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The closed sets the app draws. They live on the server so a provider list or a
 * fee policy cannot drift between builds.
 */
class CatalogController extends Controller
{
    public function index(): JsonResponse
    {
        $policy = (array) config('airlipa.protected_payment.fee_policy');

        return response()->json([
            'catalog' => [
                'currency' => (string) config('airlipa.currency'),
                'deposit_providers' => [
                    ['key' => 'airtel', 'name' => 'Airtel Money'],
                    ['key' => 'mpesa', 'name' => 'M-PESA'],
                    ['key' => 'mixbyyas', 'name' => 'Mix by YAS'],
                    ['key' => 'halopesa', 'name' => 'HaloPesa'],
                ],
                'banks' => [
                    ['key' => 'nmb', 'name' => 'NMB Bank', 'short' => 'NMB'],
                    ['key' => 'crdb', 'name' => 'CRDB Bank', 'short' => 'CRDB'],
                    ['key' => 'nbc', 'name' => 'National Bank of Commerce', 'short' => 'NBC'],
                    ['key' => 'stanbic', 'name' => 'Stanbic Bank', 'short' => 'STB'],
                    ['key' => 'kcb', 'name' => 'KCB Bank', 'short' => 'KCB'],
                    ['key' => 'azania', 'name' => 'Azania Bank', 'short' => 'AZN'],
                ],
                'bill_providers' => [
                    ['key' => 'tanesco', 'name' => 'TANESCO - Electricity (LUKU)', 'detail' => 'Electricity'],
                    ['key' => 'dawasa', 'name' => 'DAWASA - Water', 'detail' => 'Water'],
                    ['key' => 'internet', 'name' => 'Internet', 'detail' => 'Internet'],
                    ['key' => 'television', 'name' => 'Television', 'detail' => 'TV subscription'],
                    ['key' => 'education', 'name' => 'Education fees', 'detail' => 'Schools and universities'],
                    ['key' => 'utilities', 'name' => 'Other utilities', 'detail' => 'More service providers'],
                ],
                'government_services' => [
                    ['key' => 'tra', 'name' => 'TRA - Tax payment'],
                    ['key' => 'nida', 'name' => 'NIDA - Identity services'],
                    ['key' => 'business', 'name' => 'Business licence'],
                    ['key' => 'land', 'name' => 'Land rent'],
                    ['key' => 'other-government', 'name' => 'Other government service'],
                ],
                'transfer_limits' => ['min' => 1_000, 'max' => 5_000_000],
                'protected_payment' => [
                    'min_amount' => (int) config('airlipa.protected_payment.min_amount'),
                    'max_amount' => (int) config('airlipa.protected_payment.max_amount'),
                    'fee_policy' => [
                        'version' => $policy['version'],
                        'platform_fee_bps' => (int) $policy['platform_fee_bps'],
                        'partner_fee_bps' => (int) $policy['partner_fee_bps'],
                        'tax_bps' => (int) $policy['tax_bps'],
                    ],
                    'dispute_reasons' => [
                        ['code' => 'NOT_AS_DESCRIBED', 'label' => 'Not as described'],
                        ['code' => 'NEVER_ARRIVED', 'label' => 'Never arrived'],
                        ['code' => 'DAMAGED', 'label' => 'Damaged'],
                        ['code' => 'WRONG_ITEM', 'label' => 'Wrong item'],
                        ['code' => 'OTHER', 'label' => 'Something else'],
                    ],
                    'states' => [
                        ProtectedPayment::DRAFT,
                        ProtectedPayment::PAYMENT_PENDING,
                        ProtectedPayment::FUNDED_PROTECTED,
                        ProtectedPayment::FULFILMENT_IN_PROGRESS,
                        ProtectedPayment::AWAITING_ACCEPTANCE,
                        ProtectedPayment::DISPUTE_FROZEN,
                        ProtectedPayment::SETTLED,
                        ProtectedPayment::CANCELLED,
                        ProtectedPayment::EXPIRED,
                    ],
                ],
                'identity' => [
                    'document_types' => IdentityVerification::DOCUMENT_TYPES,
                ],
                'locales' => User::LOCALES,
            ],
        ]);
    }

    /**
     * Fee preview for an amount, before a contract exists.
     */
    public function quote(Request $request): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
        ]);

        return response()->json(['fees' => ProtectedPaymentService::quote((int) $data['amount'])]);
    }
}
