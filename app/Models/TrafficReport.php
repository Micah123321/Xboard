<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class TrafficReport extends Model
{
    protected $table = 'v2_traffic_report';
    protected $guarded = ['id'];
    protected $fillable = [
        'node_id', 'report_id', 'payload_hash', 'received_at', 'billed_at',
        'billing_snapshot', 'raw_upload', 'raw_download',
    ];
    public $timestamps = false;
    protected $casts = ['raw_upload' => 'integer', 'raw_download' => 'integer'];

    public static function supportsRawTotals(): bool
    {
        // Probe the active schema so rolling deploys and old fixtures keep working.
        $model = new static();
        return DB::connection($model->getConnectionName())->getSchemaBuilder()
            ->hasColumns($model->getTable(), ['raw_upload', 'raw_download']);
    }
}
