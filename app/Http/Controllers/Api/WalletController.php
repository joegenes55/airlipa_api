<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\LedgerService;
use App\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WalletController extends Controller
{
    public function __construct(private readonly WalletService $wallets) {}

    public function transactions(Request $request): JsonResponse
    {
        $request->validate([
            'kind' => ['nullable', 'in:sent,received,deposit,bill'],
            'category' => ['nullable', 'string', 'max:16'],
            'q' => ['nullable', 'string', 'max:80'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $wallet = $this->walletFor($request->user());

        $transactions = $wallet->transactions()
            ->when($request->filled('kind'), fn ($query) => $query->where('kind', $request->query('kind')))
            ->when($request->filled('category'), fn ($query) => $query->where('category', $request->query('category')))
            ->when($request->filled('q'), function ($query) use ($request): void {
                $term = '%'.$request->query('q').'%';
                $query->where(fn ($inner) => $inner->where('title', 'like', $term)->orWhere('detail', 'like', $term));
            })
            ->latest('id')
            ->limit((int) $request->query('limit', 100))
            ->get()
            ->map(fn (WalletTransaction $transaction) => $this->serialize($transaction));

        return response()->json(['transactions' => $transactions]);
    }

    public function show(Request $request, string $transaction): JsonResponse
    {
        $id = preg_match('/^TX-(\d+)$/i', $transaction, $matches) === 1
            ? (int) $matches[1]
            : (int) $transaction;

        $record = WalletTransaction::query()->whereKey($id)->first();

        $wallet = $this->walletFor($request->user());

        if ($record === null || $record->wallet_id !== $wallet->id) {
            abort(404);
        }

        return response()->json(['transaction' => $this->serialize($record)]);
    }

    public function deposit(Request $request): JsonResponse
    {
        $data = $request->validate([
            'provider' => ['required', 'string', 'max:80'],
            'destination' => ['required', 'string', 'max:32'],
            'amount' => ['required', 'integer', 'min:1000', 'max:5000000'],
        ]);

        $amount = (int) $data['amount'];

        $transaction = $this->wallets->credit(
            $request->user(),
            $amount,
            [
                'kind' => 'deposit',
                'category' => 'top_up',
                'title' => 'Wallet top-up',
                'detail' => $data['provider'].' · Sandbox top-up',
            ],
            [['account' => LedgerService::PROVIDER_CLEARING, 'side' => 'DEBIT', 'amount' => $amount]],
            'wallet.deposit',
            null,
            'Sandbox top-up',
        );

        return $this->movementResponse($request->user(), $transaction, 201);
    }

    public function transfer(Request $request): JsonResponse
    {
        $data = $request->validate([
            'recipient' => ['required', 'string', 'max:120'],
            'channel' => ['required', 'in:mobile,bank'],
            'provider' => ['required', 'string', 'max:80'],
            'destination' => ['required', 'string', 'max:32'],
            'amount' => ['required', 'integer', 'min:1000', 'max:5000000'],
        ]);

        $amount = (int) $data['amount'];
        $fee = $data['channel'] === 'bank'
            ? 500
            : min(1200, max(50, (int) round($amount / 100)));
        $destinationType = $data['channel'] === 'bank' ? 'Bank transfer' : 'Mobile wallet';

        $counters = [['account' => LedgerService::PAYOUT_CLEARING, 'side' => 'CREDIT', 'amount' => $amount]];

        if ($fee > 0) {
            $counters[] = ['account' => LedgerService::REVENUE_PLATFORM, 'side' => 'CREDIT', 'amount' => $fee];
        }

        $transaction = $this->wallets->debit(
            $request->user(),
            $amount,
            $fee,
            [
                'kind' => 'sent',
                'category' => 'transfer',
                'title' => trim($data['recipient']),
                'detail' => $data['provider'].' · '.$destinationType,
            ],
            $counters,
            'wallet.transfer',
        );

        return $this->movementResponse($request->user(), $transaction, 201);
    }

    public function bill(Request $request): JsonResponse
    {
        $data = $request->validate([
            'provider' => ['required', 'string', 'max:120'],
            'reference' => ['required', 'string', 'max:80'],
            'amount' => ['required', 'integer', 'min:1000', 'max:5000000'],
            'category' => ['nullable', 'in:bill,government'],
        ]);

        $amount = (int) $data['amount'];
        $category = $data['category'] ?? 'bill';
        $fee = 500;
        $label = $category === 'government' ? 'Sandbox government payment' : 'Sandbox bill payment';

        $transaction = $this->wallets->debit(
            $request->user(),
            $amount,
            $fee,
            [
                'kind' => 'bill',
                'category' => $category,
                'title' => trim($data['provider']),
                'detail' => $label.' · '.$this->mask($data['reference']),
            ],
            [
                ['account' => LedgerService::BILLER_CLEARING, 'side' => 'CREDIT', 'amount' => $amount],
                ['account' => LedgerService::REVENUE_PLATFORM, 'side' => 'CREDIT', 'amount' => $fee],
            ],
            'wallet.bill',
        );

        return $this->movementResponse($request->user(), $transaction, 201);
    }

    private function movementResponse(User $user, WalletTransaction $transaction, int $status): JsonResponse
    {
        $wallet = $user->wallet()->firstOrCreate([], ['balance' => 0]);

        return response()->json([
            'transaction' => $this->serialize($transaction),
            'wallet' => ['balance' => $wallet->balance, 'currency' => 'TZS'],
        ], $status);
    }

    private function walletFor(User $user): Wallet
    {
        return $user->wallet()->firstOrCreate([], ['balance' => 0]);
    }

    private function serialize(WalletTransaction $transaction): array
    {
        return [
            'id' => sprintf('TX-%06d', $transaction->id),
            'title' => $transaction->title,
            'detail' => $transaction->detail,
            'amount' => $transaction->amount,
            'fee' => $transaction->fee,
            'kind' => $transaction->kind,
            'category' => $transaction->category,
            'status' => $transaction->status,
            'date' => $transaction->created_at->format('d M Y, H:i'),
            'at' => $transaction->created_at->toIso8601String(),
        ];
    }

    private function mask(string $value): string
    {
        $digits = preg_replace('/\D/', '', $value) ?? '';

        return '••••'.substr($digits, -4);
    }
}
