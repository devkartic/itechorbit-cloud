<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApiScope extends Model
{
    protected $primaryKey = 'code';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = ['code'];
}
