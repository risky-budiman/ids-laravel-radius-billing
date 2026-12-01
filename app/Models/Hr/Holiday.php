<?php

namespace App\Models\Hr;

use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Model;

class Holiday extends Model
{
    use LogsActivity;

    protected $fillable = ['date', 'name'];

    protected $casts = ['date' => 'date'];
}
