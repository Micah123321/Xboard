<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiCreditAccountClaim extends Model
{
    protected $table = 'v2_ai_credit_account_claims';
    protected $dateFormat = 'U';
    protected $guarded = [];
    public $incrementing = false;
    protected $primaryKey = 'user_id';
    protected $casts = ['claimed_at' => 'integer', 'created_at' => 'timestamp', 'updated_at' => 'timestamp'];
}
