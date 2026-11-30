<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AppReleaseEvent extends Model
{
    protected $table = 'app_release_events';
    protected $guarded = [];
    protected $hidden = ['installation_hash', 'payload_hash'];
    protected $dateFormat = 'U';
    protected $casts = ['version_code' => 'integer', 'revision' => 'integer', 'created_at' => 'integer', 'updated_at' => 'integer'];
}
