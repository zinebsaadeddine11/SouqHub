<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class LedgerService
{
    /** @param list<array{account:string,side:string,amount_centimes:int,sub_order_id:?int}> $entries */
    public function post(string $reference, string $description, array $entries): int
    {
        $debits = 0;
        $credits = 0;
        foreach ($entries as $entry) {
            if ($entry['amount_centimes'] <= 0 || ! in_array($entry['side'], ['debit', 'credit'], true)) {
                throw new InvalidArgumentException('Invalid ledger entry.');
            }
            if ($entry['side'] === 'debit') {
                $debits += $entry['amount_centimes'];
            } else {
                $credits += $entry['amount_centimes'];
            }
        }
        if ($debits === 0 || $debits !== $credits) {
            throw new InvalidArgumentException('Ledger transaction must balance.');
        }

        return DB::transaction(function () use ($reference, $description, $entries): int {
            $id = DB::table('ledger_transactions')->insertGetId(['reference' => $reference, 'description' => $description, 'created_at' => now(), 'updated_at' => now()]);
            foreach ($entries as $entry) {
                DB::table('ledger_entries')->insert($entry + ['ledger_transaction_id' => $id, 'created_at' => now(), 'updated_at' => now()]);
            }

            return $id;
        });
    }
}
