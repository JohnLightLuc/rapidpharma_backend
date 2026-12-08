<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class BoxCollection extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'collected_at' => 'datetime',
        ];
    }

    /** Membre de la pharmacie ou administrateur. */
    public function collector(): MorphTo
    {
        return $this->morphTo('collector', 'collected_by_type', 'collected_by_id')->withTrashed();
    }

    public function box(): BelongsTo
    {
        return $this->belongsTo(CollectionBox::class, 'collection_box_id');
    }
}
