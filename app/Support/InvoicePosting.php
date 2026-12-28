<?php

namespace App\Support;

/**
 * The journal entry of an issued invoice (section 8.2 of the Scope of Work, confirmed), with no database.
 *
 *   Debit  1100 Patient receivables         the patient's share
 *   Debit  1110 Insurer & corporate recv.   the insurer's share
 *   Debit  4090 Discounts allowed           the discount
 *   Credit 40xx Revenue                     the services, by category, before discount and without VAT
 *   Credit 2300 Unearned (packages)         a package sold: its value waits there until its sessions are given
 *   Credit 2100 VAT payable                 the VAT
 *
 * Debits = patient + insurer + discount = (subtotal − discount + VAT) + discount = subtotal + VAT = credits.
 */
final class InvoicePosting
{
    /** The revenue account of each service category (the prototype's own mapping). */
    public const REVENUE = ['cons' => '4010', 'proc' => '4020', 'dent' => '4030', 'derm' => '4040', 'lab' => '4050', 'rad' => '4060', 'vac' => '4010', 'pkg' => '2300'];

    /** A package is not revenue when it is sold: it is held as unearned value (patient credits and advances) until its sessions are given. */
    public const PACKAGES = '2300';

    public const PATIENT_RECEIVABLE = '1100';
    public const INSURER_RECEIVABLE = '1110';
    public const DISCOUNTS          = '4090';
    public const VAT_PAYABLE        = '2100';

    /**
     * @param array<int, array{category: string, amount: float|int|string}> $lines the invoice lines (amount before discount, without VAT)
     * @param array{discount: float, vat: float, patient: float, insurer: float} $calc the result of InvoiceMath::calculate
     * @return array<int, array{account: string, debit: float, credit: float}>
     */
    public static function lines(array $lines, array $calc): array
    {
        $out = [];
        $add = function (string $account, float $debit, float $credit) use (&$out) {
            if ($debit > 0 || $credit > 0) {
                $out[] = ['account' => $account, 'debit' => round($debit, 2), 'credit' => round($credit, 2)];
            }
        };

        $add(self::PATIENT_RECEIVABLE, $calc['patient'], 0);
        $add(self::INSURER_RECEIVABLE, $calc['insurer'], 0);
        $add(self::DISCOUNTS, $calc['discount'], 0);

        $revenue = [];
        foreach ($lines as $line) {
            $account = self::REVENUE[$line['category']] ?? self::REVENUE['cons'];
            $revenue[$account] = round(($revenue[$account] ?? 0) + (float) $line['amount'], 2);
        }
        ksort($revenue);
        foreach ($revenue as $account => $amount) {
            $add($account, 0, $amount);
        }

        $add(self::VAT_PAYABLE, 0, $calc['vat']);

        return $out;
    }
}
