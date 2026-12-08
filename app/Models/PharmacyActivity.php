<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PharmacyActivity extends Model
{
    protected $table = 'pharmacy_activity';

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    public function pharmacy(): BelongsTo
    {
        return $this->belongsTo(Pharmacy::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(PharmacyUser::class, 'pharmacy_user_id')->withTrashed();
    }
}
