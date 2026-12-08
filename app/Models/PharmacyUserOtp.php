<?php

namespace App\Models;

use App\Models\Concerns\Otp;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PharmacyUserOtp extends Otp
{
    public function user(): BelongsTo
    {
        return $this->belongsTo(PharmacyUser::class, 'pharmacy_user_id');
    }
}
