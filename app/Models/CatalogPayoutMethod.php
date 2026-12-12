<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CatalogPayoutMethod extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['account_number'];

    protected function casts(): array
    {
        return ['account_number' => 'encrypted'];
    }
}
