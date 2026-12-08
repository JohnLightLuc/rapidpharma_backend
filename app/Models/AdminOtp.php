<?php

namespace App\Models;

use App\Models\Concerns\Otp;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdminOtp extends Otp
{
    public function admin(): BelongsTo
    {
        return $this->belongsTo(Admin::class);
    }
}
