<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AppReleaseState extends Model
{
    protected $table = 'app_release_state';
    protected $guarded = [];
    public $timestamps = false;
    protected $casts = ['sequence' => 'integer', 'revision' => 'integer'];
}
