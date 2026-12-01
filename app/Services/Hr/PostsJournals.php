<?php

namespace App\Services\Hr;

use App\Models\Journal;
use App\Models\JournalItem;
use App\Models\User;
use Carbon\CarbonImmutable;

/** Jurnal majemuk untuk penggajian & pinjaman karyawan. */
trait PostsJournals
{
    /** @param  array<int, array{0: int, 1: float}>  $lines  nilai positif = debit, negatif = kredit */
    protected function journal(CarbonImmutable $date, string $reference, string $description, array $lines, User $by): Journal
    {
        $journal = Journal::create(['date' => $date->toDateString(), 'reference' => $reference, 'description' => $description, 'created_by' => $by->id]);
        $merged = [];
        foreach ($lines as [$account, $amount]) {
            $merged[$account] = ($merged[$account] ?? 0) + round($amount, 2);
        }
        foreach ($merged as $account => $amount) {
            if (abs($amount) < 0.005) {
                continue;
            }
            JournalItem::create(['journal_id' => $journal->id, 'account_id' => $account,
                'debit' => $amount > 0 ? $amount : 0, 'credit' => $amount < 0 ? -$amount : 0]);
        }

        return $journal;
    }
}
