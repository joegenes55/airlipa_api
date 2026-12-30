<?php

namespace App\Services;

use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\ProtectedPayment;
use App\Support\Reference;
use Illuminate\Support\Facades\DB;

/**
 * Double-entry journal for every balance the API reports.
 *
 * Every entry must balance (sum of debits equals sum of credits) before it is
 * written; an unbalanced entry is a defect, not a rejection, so it throws.
 * Amounts are integer TZS — floating point money is prohibited.
 */
class LedgerService
{
    /**
     * Protected money owed to an agreement. A liability: credits increase the
     * amount held, debits settle it (release, refund or dispute decision).
     */
    public const ESCROW_PAYABLE = 'escrow:payable';

    /**
     * Spendable customer wallet balances. A liability: credits are money owed to
     * customers, debits are money they have spent or moved into protection.
     */
    public const WALLET_CONTROL = 'wallet:control';

    public const PROVIDER_CLEARING = 'provider:clearing';

    public const PAYOUT_CLEARING = 'payout:clearing';

    public const BILLER_CLEARING = 'biller:clearing';

    public const REVENUE_PLATFORM = 'revenue:platform';

    public const REVENUE_PARTNER = 'revenue:partner';

    public const TAX_PAYABLE = 'tax:payable';

    /**
     * @param  array<int, array{account: string, side: string, amount: int}>  $lines
     */
    public function post(
        string $kind,
        array $lines,
        ?ProtectedPayment $payment = null,
        ?string $memo = null,
        string $currency = 'TZS',
    ): JournalEntry {
        if ($lines === []) {
            throw new \LogicException('A journal entry needs at least two lines.');
        }

        $debits = 0;
        $credits = 0;

        foreach ($lines as $line) {
            if (! in_array($line['side'], [JournalLine::DEBIT, JournalLine::CREDIT], true)) {
                throw new \LogicException("Unknown journal side {$line['side']}.");
            }

            if (! is_int($line['amount']) || $line['amount'] <= 0) {
                throw new \LogicException('Journal amounts must be positive integers.');
            }

            $line['side'] === JournalLine::DEBIT
                ? $debits += $line['amount']
                : $credits += $line['amount'];
        }

        if ($debits !== $credits) {
            throw new \LogicException(
                "Unbalanced journal: debits {$debits} do not equal credits {$credits}.",
            );
        }

        $entry = JournalEntry::query()->create([
            'reference' => Reference::unique('JV', 'journal_entries'),
            'protected_payment_id' => $payment?->id,
            'kind' => $kind,
            'currency' => $currency,
            'memo' => $memo,
            'posted_at' => now(),
        ]);

        foreach ($lines as $line) {
            $entry->lines()->create([
                'account_code' => $line['account'],
                'side' => $line['side'],
                'amount' => $line['amount'],
            ]);
        }

        return $entry;
    }

    /**
     * Signed balance for an account: debits minus credits.
     * Holding and clearing accounts are assets, so a positive number is money held.
     */
    public function balance(string $accountCode): int
    {
        $row = JournalLine::query()
            ->selectRaw("COALESCE(SUM(CASE WHEN side = 'DEBIT' THEN amount ELSE 0 END), 0) as debits")
            ->selectRaw("COALESCE(SUM(CASE WHEN side = 'CREDIT' THEN amount ELSE 0 END), 0) as credits")
            ->where('account_code', $accountCode)
            ->first();

        return (int) $row->debits - (int) $row->credits;
    }

    /**
     * Credit-positive balance for a liability account (money owed).
     */
    public function creditBalance(string $accountCode): int
    {
        return -$this->balance($accountCode);
    }

    /**
     * Money still protected for one agreement, from posted journals only.
     */
    public function protectedHeld(ProtectedPayment $payment): int
    {
        $row = JournalLine::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->selectRaw("COALESCE(SUM(CASE WHEN journal_lines.side = 'DEBIT' THEN journal_lines.amount ELSE 0 END), 0) as debits")
            ->selectRaw("COALESCE(SUM(CASE WHEN journal_lines.side = 'CREDIT' THEN journal_lines.amount ELSE 0 END), 0) as credits")
            ->where('journal_entries.protected_payment_id', $payment->id)
            ->where('journal_lines.account_code', self::ESCROW_PAYABLE)
            ->first();

        return max(0, (int) $row->credits - (int) $row->debits);
    }

    /**
     * True when every posted entry balances. Used by tests and diagnostics, not by requests.
     */
    public function isBalanced(): bool
    {
        $unbalanced = DB::table('journal_entries')
            ->join('journal_lines', 'journal_lines.journal_entry_id', '=', 'journal_entries.id')
            ->groupBy('journal_entries.id')
            ->havingRaw("SUM(CASE WHEN journal_lines.side = 'DEBIT' THEN journal_lines.amount ELSE 0 END) <> SUM(CASE WHEN journal_lines.side = 'CREDIT' THEN journal_lines.amount ELSE 0 END)")
            ->count();

        return $unbalanced === 0;
    }
}
