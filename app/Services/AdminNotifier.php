<?php

namespace App\Services;

use App\Models\Admin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Notifications du back office (cloche). Chaque administrateur a la sienne, lue ou non : elle part vers ceux
 * qui ont accès au module, sauf s'ils ont coupé ce type d'événement dans leurs préférences.
 */
class AdminNotifier
{
    /** Catégorie : module à lire, onglet de la cloche, préférence qui la coupe (null : toujours envoyée). */
    public const CATEGORIES = [
        'kyc' => ['module' => 'kyc', 'tab' => 'off', 'pref' => 'kyc'],
        'pharma' => ['module' => 'pharmas', 'tab' => 'off', 'pref' => null],
        'garde' => ['module' => 'garde', 'tab' => 'off', 'pref' => 'garde'],
        'orgs' => ['module' => 'orgs', 'tab' => 'off', 'pref' => null],
        'recl' => ['module' => 'tickets', 'tab' => 'sup', 'pref' => 'recl'],
        'content' => ['module' => 'content', 'tab' => 'sup', 'pref' => null],
        'pay' => ['module' => 'pays', 'tab' => 'fin', 'pref' => 'pay'],
        'treso' => ['module' => 'treso', 'tab' => 'fin', 'pref' => null],
    ];

    /** Réglages par défaut, si l'administrateur n'a rien changé. */
    public const DEFAULT_PREFS = ['kyc' => true, 'recl' => true, 'garde' => true, 'pay' => false, 'digest' => true];

    public static function prefs(Admin $admin): array
    {
        return array_intersect_key(($admin->notification_prefs ?? []) + self::DEFAULT_PREFS, self::DEFAULT_PREFS);
    }

    /**
     * @param  array{screen: string, ref?: ?string}  $link  écran du back office à ouvrir
     * @return int nombre d'administrateurs notifiés
     */
    public function send(string $category, string $title, ?string $sub, array $link, ?Admin $except = null): int
    {
        $rule = self::CATEGORIES[$category];
        $rows = Admin::where('status', 'active')->when($except, fn ($q) => $q->whereKeyNot($except->id))->get()
            ->filter(fn (Admin $admin) => $admin->canRead($rule['module']) && ($rule['pref'] === null || self::prefs($admin)[$rule['pref']]))
            ->map(fn (Admin $admin) => [
                'id' => (string) Str::uuid(),
                'type' => 'admin.'.$category,
                'notifiable_type' => $admin->getMorphClass(),
                'notifiable_id' => $admin->id,
                'data' => json_encode(['category' => $category, 'title' => $title, 'sub' => $sub, 'link' => $link], JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        if ($rows->isNotEmpty()) {
            DB::table('notifications')->insert($rows->values()->all());
        }

        return $rows->count();
    }

    /** Envoi qui ne doit jamais faire échouer l'action qui l'a déclenché. */
    public static function notify(string $category, string $title, ?string $sub, array $link, ?Admin $except = null): void
    {
        rescue(fn () => app(self::class)->send($category, $title, $sub, $link, $except), report: true);
    }
}
