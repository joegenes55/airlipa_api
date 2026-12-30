<?php

namespace App\Services;

use App\Exceptions\DomainRejection;
use App\Models\ProtectedPayment;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;

/**
 * The only place wallet balances change.
 *
 * A wallet movement and its journal entry commit together. When the caller has
 * already posted the journal (an escrow release posts one release journal for
 * several accounts), it passes null counter-lines and the wallet is updated
 * without a second, double-counted entry.
 */
class WalletService
{
    public function __construct(private readonly LedgerService $ledger) {}

    /**
     * Move money into a wallet.
     *
     * @param  array{kind: string, title: string, detail: string, category: string, fee?: int, status?: string}  $transaction
     * @param  array<int, array{account: string, side: string, amount: int}>|null  $counterLines  Debit lines that fund this credit; null when the journal is already posted.
     */
    public function credit(
        User $user,
        int $amount,
        array $transaction,
        ?array $counterLines = null,
        string $journalKind = 'wallet.credit',
        ?ProtectedPayment $payment = null,
        ?string $memo = null,
    ): WalletTransaction {
        $wallet = $this->lockWallet($user);

        if ($counterLines !== null) {
            $lines = $counterLines;
            $lines[] = ['account' => LedgerService::WALLET_CONTROL, 'side' => 'CREDIT', 'amount' => $amount];
            $this->ledger->post($journalKind, $lines, $payment, $memo ?? $transaction['title']);
        }

        $wallet->balance += $amount;
        $wallet->save();

        return $wallet->transactions()->create([
            'kind' => $transaction['kind'],
            'category' => $transaction['category'],
            'title' => $transaction['title'],
            'detail' => $transaction['detail'],
            'amount' => $amount,
            'fee' => $transaction['fee'] ?? 0,
            'status' => $transaction['status'] ?? 'Simulated',
        ]);
    }

    /**
     * Move money out of a wallet. The amount and the fee are both taken from the
     * balance, so the journal credits their sum.
     *
     * @param  array{kind: string, title: string, detail: string, category: string, status?: string}  $transaction
     * @param  array<int, array{account: string, side: string, amount: int}>|null  $counterLines  Credit lines describing where the money went; null when the journal is already posted.
     */
    public function debit(
        User $user,
        int $amount,
        int $fee,
        array $transaction,
        ?array $counterLines = null,
        string $journalKind = 'wallet.debit',
        ?ProtectedPayment $payment = null,
        ?string $memo = null,
    ): WalletTransaction {
        $total = $amount + $fee;

        if ($amount <= 0) {
            throw new DomainRejection('AMOUNT_MISMATCH', 'The amount must be greater than zero.', 422, 'amount');
        }

        $wallet = $this->lockWallet($user);

        if ($wallet->balance < $total) {
            throw new DomainRejection(
                'INSUFFICIENT_FUNDS',
                'Your wallet balance cannot cover this amount and fee.',
                422,
                'amount',
            );
        }

        if ($counterLines !== null) {
            $lines = [['account' => LedgerService::WALLET_CONTROL, 'side' => 'DEBIT', 'amount' => $total]];
            foreach ($counterLines as $line) {
                $lines[] = $line;
            }
            $this->ledger->post($journalKind, $lines, $payment, $memo ?? $transaction['title']);
        }

        $wallet->balance -= $total;
        $wallet->save();

        return $wallet->transactions()->create([
            'kind' => $transaction['kind'],
            'category' => $transaction['category'],
            'title' => $transaction['title'],
            'detail' => $transaction['detail'],
            'amount' => $amount,
            'fee' => $fee,
            'status' => $transaction['status'] ?? 'Simulated',
        ]);
    }

    /**
     * Lock the wallet row for the duration of the caller's transaction.
     */
    public function lockWallet(User $user): Wallet
    {
        $wallet = $user->wallet()->firstOrCreate([], ['balance' => 0]);

        return Wallet::query()->whereKey($wallet->id)->lockForUpdate()->firstOrFail();
    }
}
