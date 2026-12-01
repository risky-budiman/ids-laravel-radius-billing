<?php

namespace App\Models;

use App\Traits\LogsActivity;

use Illuminate\Database\Eloquent\Model;

class ChartOfAccount extends Model
{
    use LogsActivity;

    protected $fillable = ['code', 'name', 'type', 'parent_id', 'is_active'];

    protected $appends = ['balance'];

    public function getBalanceAttribute()
    {
        // 1. Direct balance of this account
        $query = \App\Models\JournalItem::where('account_id', $this->id);
        $debit = $query->sum('debit');
        $credit = $query->sum('credit');

        $directBalance = 0;
        if (in_array($this->type, ['asset', 'expense'])) {
            $directBalance = $debit - $credit;
        } else {
            $directBalance = $credit - $debit;
        }

        // 2. Add balances of children recursively
        $childrenBalance = $this->children->sum('balance');

        return $directBalance + $childrenBalance;
    }

    /**
     * Akun induk (header) = akun yang punya akun rincian di bawahnya (mis. 1000, 5000). Akun induk hanya
     * untuk pengelompokan; transaksi kas/bank & jurnal manual wajib memakai akun rincian.
     */
    public function isHeader(): bool
    {
        return $this->relationLoaded('children') ? $this->children->isNotEmpty() : $this->children()->exists();
    }

    /** Akun yang boleh dipilih saat input transaksi (bukan akun induk). */
    public function scopePostable($query)
    {
        return $query->whereDoesntHave('children');
    }

    /**
     * Akun induk Pendapatan/Beban yang punya mutasi langsung (seharusnya kosong). Dipakai peringatan dashboard.
     *
     * @return \Illuminate\Support\Collection<int, array{id:int, code:string, name:string, type:string, amount:float, count:int}>
     */
    public static function headerPostings(?string $startDate = null, ?string $endDate = null): \Illuminate\Support\Collection
    {
        return static::whereIn('type', array_merge(self::INCOME_TYPES, self::EXPENSE_TYPES))
            ->has('children')
            ->with(['journalItems' => fn ($q) => $q->when($startDate && $endDate,
                fn ($q) => $q->whereHas('journal', fn ($jq) => $jq->whereBetween('date', [$startDate, $endDate])))])
            ->orderBy('code')
            ->get()
            ->filter(fn ($a) => $a->journalItems->isNotEmpty())
            ->map(fn ($a) => [
                'id' => $a->id,
                'code' => (string) $a->code,
                'name' => (string) $a->name,
                'type' => (string) $a->type,
                'amount' => (float) (in_array($a->type, self::EXPENSE_TYPES, true)
                    ? $a->journalItems->sum('debit') - $a->journalItems->sum('credit')
                    : $a->journalItems->sum('credit') - $a->journalItems->sum('debit')),
                'count' => $a->journalItems->count(),
            ])
            ->filter(fn ($p) => abs($p['amount']) >= 0.5)
            ->values();
    }

    public const INCOME_TYPES = ['income', 'revenue'];

    public const EXPENSE_TYPES = ['expense', 'cost_of_sales'];

    public function parent()
    {
        return $this->belongsTo(ChartOfAccount::class, 'parent_id');
    }

    public function children()
    {
        return $this->hasMany(ChartOfAccount::class, 'parent_id');
    }

    public function journalItems()
    {
        return $this->hasMany(JournalItem::class, 'account_id');
    }
}
