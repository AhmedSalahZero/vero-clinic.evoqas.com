<?php

namespace App\Support;

/**
 * What the clinic already had on its first day, turned into journal entries — with no database.
 *
 * Input (all amounts in the clinic's main currency):
 *   cash       [{branch_id, amount}, …]            money in each branch's cash box
 *   bank       amount                              money in the bank
 *   stock      amount                              the value of the stock on the shelves (the item list comes with the pharmacy phase)
 *   equipment  [{name, group, cost, accumulated}]  group = medical | furniture; accumulated = already depreciated
 *   owing      [{patient_id, amount}, …]           patients who still owe the clinic
 *   advances   [{patient_id, amount}, …]           patients who paid ahead (the clinic owes them that credit)
 *   insurers   [{insurer_id, amount}, …]           insurance companies that still owe the clinic
 *   suppliers  [{supplier_id, amount}, …]          suppliers the clinic still owes
 *
 * Output: the entries to post, and the totals. The owners' share (3000) is the balancing figure: what the clinic has minus what it owes,
 * so an opening balance can never be "out of balance" (it can be below zero if the clinic owes more than it has).
 *   · one entry per branch for its cash (the branch is kept on the entry, so every branch's cash balance starts right);
 *   · one entry for everything that belongs to the whole clinic: bank, stock, equipment, what patients owe, what is held for patients.
 */
final class OpeningMath
{
    /** The asset account for each kind of equipment. */
    public const EQUIPMENT_ACCOUNTS = ['medical' => '1300', 'furniture' => '1310'];

    /**
     * @return array{entries: array<int, array{branch_id: ?int, memo: string, lines: array<int, array{account: string, debit: float, credit: float}>}>, assets: float, liabilities: float, equity: float}
     *
     * @throws \InvalidArgumentException when an equipment row is already depreciated by more than it cost
     */
    public static function build(array $in): array
    {
        $entries = [];
        $assets  = 0.0;

        // cash: one entry per branch
        $cashByBranch = [];
        foreach ($in['cash'] ?? [] as $row) {
            $amount = round((float) ($row['amount'] ?? 0), 2);
            $branch = (int) ($row['branch_id'] ?? 0);
            if ($amount > 0) {
                $cashByBranch[$branch] = round(($cashByBranch[$branch] ?? 0) + $amount, 2);
            }
        }
        ksort($cashByBranch);
        foreach ($cashByBranch as $branchId => $amount) {
            $entries[] = [
                'branch_id' => $branchId, 'memo' => 'Opening balance — cash',
                'lines' => [['account' => '1000', 'debit' => $amount, 'credit' => 0.0], ['account' => '3000', 'debit' => 0.0, 'credit' => $amount]],
            ];
            $assets += $amount;
        }

        // the rest belongs to the whole clinic
        $debits = [];
        $bank   = round((float) ($in['bank'] ?? 0), 2);
        $stock  = round((float) ($in['stock'] ?? 0), 2);
        if ($bank > 0) {
            $debits['1010'] = $bank;
        }
        if ($stock > 0) {
            $debits['1200'] = $stock;
        }

        $accumulated = 0.0;
        foreach ($in['equipment'] ?? [] as $row) {
            $group = $row['group'] ?? 'medical';
            $cost  = round((float) ($row['cost'] ?? 0), 2);
            $acc   = round((float) ($row['accumulated'] ?? 0), 2);
            if ($acc > $cost + 0.004) {
                throw new \InvalidArgumentException('Equipment cannot be depreciated by more than it cost.');
            }
            if ($cost > 0) {
                $code = self::EQUIPMENT_ACCOUNTS[$group] ?? self::EQUIPMENT_ACCOUNTS['medical'];
                $debits[$code] = round(($debits[$code] ?? 0) + $cost, 2);
                $accumulated   = round($accumulated + $acc, 2);
            }
        }
        // patients who owe the clinic (an asset) and patients who paid ahead (the clinic owes them)
        $owing = 0.0;
        foreach ($in['owing'] ?? [] as $row) {
            $owing = round($owing + max(0, round((float) ($row['amount'] ?? 0), 2)), 2);
        }
        $advances = 0.0;
        foreach ($in['advances'] ?? [] as $row) {
            $advances = round($advances + max(0, round((float) ($row['amount'] ?? 0), 2)), 2);
        }
        $insurers = 0.0;
        foreach ($in['insurers'] ?? [] as $row) {
            $insurers = round($insurers + max(0, round((float) ($row['amount'] ?? 0), 2)), 2);
        }
        $suppliers = 0.0;
        foreach ($in['suppliers'] ?? [] as $row) {
            $suppliers = round($suppliers + max(0, round((float) ($row['amount'] ?? 0), 2)), 2);
        }
        if ($owing > 0) {
            $debits['1100'] = $owing;
        }
        if ($insurers > 0) {
            $debits['1110'] = $insurers;
        }
        ksort($debits);

        if ($debits || $advances > 0 || $suppliers > 0) {
            $lines = [];
            foreach ($debits as $code => $amount) {
                $lines[] = ['account' => (string) $code, 'debit' => $amount, 'credit' => 0.0];
            }
            if ($accumulated > 0) {
                $lines[] = ['account' => '1390', 'debit' => 0.0, 'credit' => $accumulated];
            }
            if ($suppliers > 0) {
                $lines[] = ['account' => '2000', 'debit' => 0.0, 'credit' => $suppliers];
            }
            if ($advances > 0) {
                $lines[] = ['account' => '2300', 'debit' => 0.0, 'credit' => $advances];
            }
            $net = round(array_sum($debits) - $accumulated - $advances - $suppliers, 2);       // what is left for the owners (can be below zero)
            if ($net > 0) {
                $lines[] = ['account' => '3000', 'debit' => 0.0, 'credit' => $net];
            } elseif ($net < 0) {
                $lines[] = ['account' => '3000', 'debit' => round(-$net, 2), 'credit' => 0.0];
            }
            $entries[] = ['branch_id' => null, 'memo' => 'Opening balance — bank, stock, equipment, patients, insurers and suppliers', 'lines' => $lines];
            $assets += round(array_sum($debits) - $accumulated, 2);
        }

        $assets      = round($assets, 2);
        $liabilities = round($advances + $suppliers, 2);     // what is held for patients, and what suppliers are still owed

        return ['entries' => $entries, 'assets' => $assets, 'liabilities' => $liabilities, 'equity' => round($assets - $liabilities, 2)];
    }
}
