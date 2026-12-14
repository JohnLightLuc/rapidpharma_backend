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

    /** Modules du back office. */
    public const MODULES = ['dash', 'kyc', 'pharmas', 'boxes', 'garde', 'orgs', 'clients', 'searches', 'subs', 'sante', 'treso', 'pays', 'tarifs', 'tickets', 'content', 'params', 'admins'];

    protected $guarded = ['id'];

    protected $hidden = ['invite_token'];

    protected function casts(): array
    {
        return [
            'notification_prefs' => 'array',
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

    /** Accès par module, sans ceux qui sont interdits : ['kyc' => 'w', 'dash' => 'r']. */
    public function access(): array
    {
        return array_filter(array_combine(self::MODULES, array_map($this->accessTo(...), self::MODULES)));
    }

    /** Inscrit une action au journal d'audit (RG-08). */
    public function audit(string $action, ?string $target = null, array $meta = []): void
    {
        $this->auditLogs()->create(['action' => $action, 'target' => $target, 'meta' => $meta ?: null, 'ip' => request()->ip()]);
    }

    /** 'w' (modification), 'r' (lecture) ou null (aucun accès). */
    private function accessTo(string $module): ?string
    {
        $access = config("roles.{$this->role}.access", []);

        return $access === '*' ? 'w' : ($access[$module] ?? null);
    }
}
