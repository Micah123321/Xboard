<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AppReleaseArtifact extends Model
{
    protected $table = 'app_release_artifacts';
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = [];
    protected $hidden = ['storage_path'];
    protected $dateFormat = 'U';
    protected $casts = [
        'size' => 'integer', 'min_sdk' => 'integer', 'target_sdk' => 'integer',
        'revision' => 'integer', 'verified_at' => 'integer',
        'created_at' => 'integer', 'updated_at' => 'integer',
    ];

    protected static function booted(): void
    {
        static::updating(function (): void { throw new \LogicException('App artifacts are immutable.'); });
        static::deleting(function (): void { throw new \LogicException('App artifacts are immutable.'); });
    }

    public function release(): BelongsTo
    {
        return $this->belongsTo(AppRelease::class, 'release_id');
    }
}
