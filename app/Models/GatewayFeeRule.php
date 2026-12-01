<?php

namespace App\Models;

use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Model;

/** Tarif biaya gateway per metode bayar: biaya = nominal × persen + tetap. */
class GatewayFeeRule extends Model
{
    use LogsActivity;

    protected $fillable = ['provider', 'method', 'label', 'percent', 'fixed', 'is_active'];

    protected $casts = ['percent' => 'float', 'fixed' => 'float', 'is_active' => 'boolean'];

    public function feeFor(float $amount): float
    {
        return round($amount * $this->percent / 100 + $this->fixed);
    }

    public function activityIdentifier(): string
    {
        return strtoupper($this->provider) . ' ' . $this->method;
    }
}
