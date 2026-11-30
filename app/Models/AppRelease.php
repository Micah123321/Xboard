<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AppRelease extends Model
{
    protected $table = 'app_releases';
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = [];
    protected $dateFormat = 'U';
    protected $casts = [
        'version_code' => 'integer', 'min_supported_version_code' => 'integer',
        'force_update' => 'boolean', 'rollout_percent' => 'integer', 'revision' => 'integer',
        'published_at' => 'integer', 'mandatory_after' => 'integer',
        'created_at' => 'integer', 'updated_at' => 'integer',
    ];

    public function artifacts(): HasMany
    {
        return $this->hasMany(AppReleaseArtifact::class, 'release_id')->orderBy('abi')->orderBy('id');
    }
}
