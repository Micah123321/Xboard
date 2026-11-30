<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AppReleaseManifest extends Model
{
    protected $table = 'app_release_manifests';
    protected $guarded = [];
    protected $primaryKey = 'channel';
    public $incrementing = false;
    protected $keyType = 'string';
    protected $dateFormat = 'U';
    protected $casts = ['sequence' => 'integer', 'revision' => 'integer', 'expires_at' => 'integer'];
}
