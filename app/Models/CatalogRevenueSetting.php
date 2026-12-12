<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CatalogRevenueSetting extends Model
{
    public $incrementing = false;

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    protected $guarded = [];
}
