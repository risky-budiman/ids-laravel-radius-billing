<?php

namespace App\Models;

use App\Traits\LogsActivity;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BankAccount extends Model
{
    use HasFactory, LogsActivity;

    protected $fillable = [
        'chart_of_account_id',
        'bank_name',
        'account_name',
        'account_number',
        'moota_bank_id',
        'type',
        'user_id',
        'balance',
        'is_active',
        'description',
    ];

    public function chartOfAccount()
    {
        return $this->belongsTo(ChartOfAccount::class);
    }

    protected $casts = [
        'balance' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function transactions()
    {
        return $this->hasMany(BankTransaction::class);
    }

    /**
     * Rekening "KAS TUNAI" untuk pembayaran tunai tanpa rekening dipilih. Dibuat bila belum ada dan ditautkan ke
     * 1101 Kas Tunai. Dulu dibuat tanpa akun sehingga jurnalnya jatuh ke cadangan 1102 Bank BCA (kas tercatat
     * sebagai saldo bank). Tautan yang sudah diatur admin tidak diubah.
     */
    public static function defaultCash(): self
    {
        $cashCoa = ChartOfAccount::where('code', '1101')->value('id');
        $account = static::firstOrCreate(
            ['bank_name' => 'KAS TUNAI'],
            ['account_name' => 'Kas Kantor Utama', 'type' => 'cash', 'is_active' => true, 'chart_of_account_id' => $cashCoa]
        );
        if (! $account->chart_of_account_id && $cashCoa) {
            $account->update(['chart_of_account_id' => $cashCoa]);
        }

        return $account;
    }

    public function activityIdentifier(): string
    {
        return trim($this->bank_name . ' · ' . $this->account_name);
    }
}
