<?php

namespace App\Models\Hr;

use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Model;

class OfficeLocation extends Model
{
    use LogsActivity;

    protected $fillable = ['name', 'latitude', 'longitude', 'radius', 'is_active'];

    protected $casts = ['latitude' => 'float', 'longitude' => 'float', 'radius' => 'integer', 'is_active' => 'boolean'];

    /** Jarak (meter) dari titik ini ke koordinat lain — rumus haversine. */
    public function distanceTo(float $lat, float $lng): int
    {
        $r = 6371000;
        $dLat = deg2rad($lat - $this->latitude);
        $dLng = deg2rad($lng - $this->longitude);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($this->latitude)) * cos(deg2rad($lat)) * sin($dLng / 2) ** 2;

        return (int) round($r * 2 * atan2(sqrt($a), sqrt(1 - $a)));
    }
}
