<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Message laissé sur la landing page par un visiteur sans compte. */
class ContactMessage extends Model
{
    public const STATUSES = ['new' => 'Nouveau', 'in_progress' => 'En cours', 'done' => 'Traité'];

    public const PROFILES = ['patient' => 'Patient', 'pharmacie' => 'Pharmacie', 'partenaire' => 'Partenaire', 'autre' => 'Autre'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['handled_at' => 'datetime'];
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'assigned_to');
    }

    public function getRouteKeyName(): string
    {
        return 'ref';
    }
}
