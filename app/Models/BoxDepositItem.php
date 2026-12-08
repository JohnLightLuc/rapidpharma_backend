<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BoxDepositItem extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'expiry_date' => 'date',
        ];
    }

    public function deposit(): BelongsTo
    {
        return $this->belongsTo(BoxDeposit::class, 'box_deposit_id');
    }
}
