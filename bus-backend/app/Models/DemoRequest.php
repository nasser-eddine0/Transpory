<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DemoRequest extends Model
{
    protected $fillable = [
        'school_name',
        'city',
        'email',
        'fleet_size',
        'status',
    ];
}
