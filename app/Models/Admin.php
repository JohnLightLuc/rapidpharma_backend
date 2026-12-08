<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

/** Membre de l'équipe RapidPharma. Ses accès dépendent de son rôle (config/roles.php). */
class Admin extends Authenticatable
{
    use HasApiTokens, Notifiable;

    protected $guarded = ['id'];

    protected $hidden = ['invite_token'];

    protected function casts(): array
    {
        return [
            'last_login_at' => 'datetime',
            'invite_expires_at' => 'datetime',
        ];
    }

    public function inviter(): BelongsTo
    {
        return $this->belongsTo(self::class, 'invited_by');
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class, 'assigned_to');
    }

    public function canRead(string $module): bool
    {
        return $this->accessTo($module) !== null;
    }

    public function canWrite(string $module): bool
    {
        return $this->accessTo($module) === 'w';
    }

    /** 'w' (modification), 'r' (lecture) ou null (aucun accès). */
    private function accessTo(string $module): ?string
    {
        $access = config("roles.{$this->role}.access", []);

        return $access === '*' ? 'w' : ($access[$module] ?? null);
    }
}
