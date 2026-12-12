<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\CollectionBox;
use App\Models\ContactMessage;
use App\Models\Pharmacy;
use App\Models\Reservation;
use App\Models\Search;
use App\Models\Ticket;
use App\Support\SearchSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Accueil du back office. Les alertes et les dernières recherches suivent les modules du rôle. */
class DashboardController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $admin = $request->user();
        $today = today();
        $week = Search::where('created_at', '>=', now()->subDays(7));
        $total = (clone $week)->count();

        $alerts = [
            ['key' => 'applications', 'module' => 'kyc', 'label' => 'Inscriptions à valider', 'count' => fn () => Pharmacy::whereIn('status', ['pending', 'more'])->count()],
            ['key' => 'tickets', 'module' => 'tickets', 'label' => 'Tickets non assignés', 'count' => fn () => Ticket::whereNull('assigned_to')->whereNotIn('status', ['solved', 'closed'])->count()],
            ['key' => 'contact_messages', 'module' => 'tickets', 'label' => 'Messages du site non traités', 'count' => fn () => ContactMessage::where('status', 'new')->count()],
            ['key' => 'boxes', 'module' => 'boxes', 'label' => 'Box à vider', 'count' => fn () => CollectionBox::where('status', 'active')->get()->filter->needsEmptying()->count()],
            ['key' => 'searches', 'module' => 'searches', 'label' => 'Recherches sans réponse', 'count' => fn () => Search::where('status', 'no_answer')->count()],
            ['key' => 'pharmacies', 'module' => 'pharmas', 'label' => 'Pharmacies sans réponse répétées', 'count' => fn () => Pharmacy::where('status', 'active')->where('unanswered_streak', '>=', SearchSettings::get('unanswered_alert_after'))->count()],
        ];

        return response()->json(['data' => [
            'figures' => [
                'searches_today' => Search::where('created_at', '>=', $today)->count(),
                'answer_rate_7d' => $total ? (int) round((clone $week)->has('responses')->count() / $total * 100) : null,
                'reservations_today' => Reservation::where('created_at', '>=', $today)->count(),
                'active_pharmacies' => Pharmacy::where('status', 'active')->count(),
                'clients' => Client::whereNull('anonymized_at')->count(),
            ],
            'alerts' => collect($alerts)->filter(fn (array $a) => $admin->canRead($a['module']))
                ->map(fn (array $a) => ['key' => $a['key'], 'label' => $a['label'], 'count' => ($a['count'])()])->values(),
            'latest_searches' => $admin->canRead('searches')
                ? Search::with('client')->latest('id')->limit(8)->get()->map(fn (Search $s) => [
                    'ref' => $s->ref,
                    'client' => $s->client->anonymized_at ? 'Compte supprimé' : trim($s->client->prenoms.' '.$s->client->nom),
                    'mode' => $s->mode,
                    'zone' => $s->zone_label,
                    'status' => $s->status,
                    'created_at' => $s->created_at->toIso8601String(),
                ])
                : null,
        ]]);
    }
}
