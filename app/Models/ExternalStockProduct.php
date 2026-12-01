<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Provider directory only; local product identity and commercial data live separately. */
class ExternalStockProduct extends Model
{
    protected $fillable = ['code', 'name', 'is_listed', 'data_present', 'synced_at'];

    protected function casts(): array
    {
        return ['is_listed' => 'boolean', 'data_present' => 'boolean', 'synced_at' => 'datetime'];
    }
}
