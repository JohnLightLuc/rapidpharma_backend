<?php

namespace Database\Seeders;

use App\Models\Admin;
use App\Models\Article;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\CollectionBox;
use App\Models\ContactMessage;
use App\Models\GardePlanning;
use App\Models\Organisme;
use App\Models\Payment;
use App\Models\Pharmacy;
use App\Models\PharmacyUser;
use App\Models\Search;
use App\Models\SearchCode;
use App\Models\Ticket;
use App\Models\WalletTransaction;
use App\Services\AdminNotifier;
use App\Services\GardePlanningService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Données de démonstration du back office : officines de Yopougon, patients, un mois de recherches, paiements et abonnements.
 * Locale seulement (`php artisan db:seed --class=DemoSeeder`). Relancer le seeder remplace les recherches de démonstration.
 */
class DemoSeeder extends Seeder
{
    /** [code, nom, quartier, titulaire, téléphone, statut, requêtes sans réponse de suite, lat, lng, taux de réponse visé] */
    private const PHARMACIES = [
        ['OFF-0202', 'Pharmacie Sainte Rita', 'Selmer', 'Dr Kouassi Aya', '0708412210', 'active', 0, 5.3445, -4.0862, .97],
        ['OFF-0205', 'Pharmacie du Banco', 'Banco 2', 'Dr Traoré Ibrahim', '0544189233', 'active', 0, 5.3560, -4.0700, .94],
        ['OFF-0208', 'Pharmacie Niangon Lokoa', 'Niangon Sud', 'Dr Yao Konan', '0777201456', 'active', 1, 5.3180, -4.0960, .91],
        ['OFF-0211', 'Pharmacie des Toits Rouges', 'Toits Rouges', 'Dr N’Guessan Marie', '0102338741', 'active', 6, 5.3390, -4.0730, .55],
        ['OFF-0214', 'Pharmacie Siporex', 'Siporex', 'Dr Bamba Fatou', '0749610822', 'active', 0, 5.3335, -4.0790, .95],
        ['OFF-0217', 'Pharmacie Maroc Ananeraie', 'Ananeraie', 'Dr Koné Seydou', '0506721903', 'active', 2, 5.3480, -4.0640, .89],
        ['OFF-0220', 'Pharmacie Sicogi', 'Sicogi', 'Dr Ouattara Awa', '0710556387', 'suspended', 0, 5.3290, -4.0880, .78],
        ['OFF-0223', 'Pharmacie Andokoi', 'Andokoi', 'Dr Diabaté Moussa', '0141902714', 'active', 0, 5.3620, -4.0820, .93],
        ['OFF-0226', 'Pharmacie Wassakara', 'Wassakara', 'Dr Gnagne Paul', '0585324670', 'active', 1, 5.3360, -4.0950, .90],
        ['OFF-0229', 'Pharmacie Port-Bouët 2', 'Port-Bouët 2', 'Dr Kacou Eric', '0758143925', 'active', 5, 5.3230, -4.0800, .61],
        ['OFF-0232', 'Pharmacie Camp Militaire', 'Camp Militaire', 'Dr Aké Brou', '0173268149', 'active', 0, 5.3289, -4.0641, .92],
    ];

    /** [nom, prénoms, téléphone, formule (null = libre), solde, statut] */
    private const CLIENTS = [
        ['Konan', 'Adjoua', '0712457890', 'annuel', 300, 'active'], ['Kouadio', 'Serge', '0566210913', 'annuel', 200, 'active'],
        ['Bamba', 'Aminata', '0140885267', 'mensuel', 0, 'active'], ['Yao', 'Christelle', '0703914620', 'trimestriel', 500, 'active'],
        ['Diallo', 'Mamadou', '0519703358', null, 0, 'active'], ['Kassi', 'Jean-Marc', '0784126005', null, 400, 'suspended'],
        ['Touré', 'Salimata', '0127548931', 'annuel', 1000, 'active'], ['Ehui', 'Roland', '0593081744', 'mensuel', 100, 'active'],
        ['Soro', 'Mariam', '0147220961', null, 500, 'active'], ['Assi', 'Brigitte', '0759031284', 'trimestriel', 0, 'active'],
        ['Gbagbo', 'Line', '0190442673', null, 300, 'active'], ['Ouattara', 'Yves', '0766029117', 'mensuel', 200, 'active'],
        ['Koné', 'Fatim', '0522613048', 'annuel', 100, 'active'], ['N’Guessan', 'Paul', '0731580462', 'annuel', 0, 'active'],
    ];

    private const PRICES = ['mensuel' => 500, 'trimestriel' => 1250, 'annuel' => 4000];

    private const METHODS = ['orange_money', 'mtn_momo', 'moov_money', 'wave'];

    public function run(): void
    {
        mt_srand(2611);
        $pharmacies = $this->pharmacies();
        $clients = $this->clients();
        $this->searches($pharmacies, $clients);
        $this->payments($clients);
        $this->applications();
        $this->boxes($pharmacies, $clients);
        $this->gardes($pharmacies);
        $this->health($clients);
        $this->tickets($pharmacies, $clients);
        $this->articles($pharmacies);
        $this->contactMessages();
        $this->pastSubscriptions($clients);
        $this->officialList();
        $this->operatorFees();
        $this->payouts();
        $this->articleShares($clients);
        $this->attendance();
        $this->adminNotifications();
        $this->call(PharmacySpaceSeeder::class);
        foreach ($clients as $i => $client) {
            $client->organismes()->sync(Organisme::where('status', 'ok')->orderBy('id')->skip($i % 4)->take(1 + $i % 3)->pluck('id'));
        }
    }

    /** Liste officielle des officines : les pharmacies du réseau et les dossiers en cours, sauf deux numéros inconnus. */
    private function officialList(): void
    {
        DB::table('official_pharmacies')->delete();
        $rows = Pharmacy::whereNotIn('code', ['OFF-0264', 'OFF-0281'])->whereNotNull('agrement')->get(['agrement', 'name', 'commune', 'quartier', 'titulaire'])
            ->map(fn (Pharmacy $p) => $p->only('agrement', 'name', 'commune', 'quartier', 'titulaire') + ['created_at' => now()->subDays(15), 'updated_at' => now()->subDays(15)]);
        DB::table('official_pharmacies')->insert($rows->all());
    }

    /** Frais réels donnés par l'opérateur sur les paiements du dernier mois ; les plus anciens restent estimés. */
    private function operatorFees(): void
    {
        $rates = config('rapidpharma.operator_fees');
        Payment::where('ref', 'like', 'PAY-DEMO%')->where('status', 'success')->where('method', '!=', 'wallet')->where('paid_at', '>=', now()->subDays(30))->get()
            ->each(fn (Payment $p) => $p->update(['fee' => (int) ceil($p->amount * ($rates[$p->method] ?? 0) / 100)]));
    }

    /** Virements vers le compte de la société : deux exécutés, un en attente. */
    private function payouts(): void
    {
        DB::table('payouts')->delete();
        $aicha = Admin::where('role', 'super')->orderBy('id')->first();
        $finance = Admin::where('role', 'finance')->orderBy('id')->first() ?? $aicha;
        foreach ([[2, 'paid', 145000, 'SGBCI-VIR-778120'], [1, 'paid', 162500, 'SGBCI-VIR-781344'], [0, 'requested', 60000, null]] as $i => [$months, $status, $amount, $bank]) {
            $at = now()->subMonthsNoOverflow($months)->startOfMonth()->addDays(4)->setTime(17, 0);
            if ($months === 0) {
                $at = now()->subHours(3);
            }
            DB::table('payouts')->insert(['ref' => 'VIR-'.$at->format('ym').'-'.sprintf('%04d', $i + 1), 'amount' => $amount, 'status' => $status,
                'note' => 'Reversement du mois', 'bank_reference' => $bank, 'requested_by' => $finance?->id, 'handled_by' => $status === 'paid' ? $aicha?->id : null,
                'paid_at' => $status === 'paid' ? $at->copy()->addDay() : null, 'created_at' => $at, 'updated_at' => $at]);
        }
    }

    private function articleShares(array $clients): void
    {
        DB::table('article_shares')->delete();
        $articles = Article::where('status', 'published')->pluck('id');
        $rows = [];
        foreach ($articles as $id) {
            for ($k = 0, $n = mt_rand(3, 14); $k < $n; $k++) {
                $rows[] = ['article_id' => $id, 'client_id' => $clients[mt_rand(0, count($clients) - 1)]->id,
                    'channel' => ['whatsapp', 'whatsapp', 'whatsapp', 'facebook', 'sms', 'copy'][mt_rand(0, 5)], 'created_at' => now()->subMinutes(mt_rand(30, 60 * 24 * 40))];
            }
        }
        DB::table('article_shares')->insert($rows);
    }

    /** Présence indiquée par les patients pour une partie des rendez-vous passés. */
    private function attendance(): void
    {
        DB::table('appointments')->whereNull('cancelled_at')->where('scheduled_at', '<', now())->orderBy('id')->get(['id'])
            ->each(fn ($a, $i) => DB::table('appointments')->where('id', $a->id)->update(['attended' => [true, true, false, null][$i % 4]]));
    }

    /** Cloche : les mêmes événements pour chaque administrateur, filtrés par ses accès ; les plus anciens sont lus. */
    private function adminNotifications(): void
    {
        DB::table('notifications')->where('type', 'like', 'admin.%')->delete();
        $events = [
            [12, 'kyc', 'Nouvelle inscription · Pharmacie Keneya', 'Dossier OFF-0287 soumis par Dr Coulibaly Mariam', ['screen' => 'kyc', 'ref' => 'OFF-0287']],
            [40, 'recl', 'Demande de recrédit · Diallo Mamadou', 'Recherche restée sans réponse dans le délai', ['screen' => 'tickets']],
            [95, 'pay', 'Échecs de paiement en hausse', '8 % d’échecs sur la dernière heure (3 sur 37)', ['screen' => 'payments']],
            [150, 'pharma', 'Officine sans réponse · Pharmacie Port-Bouët 2', '5 requêtes successives sans réponse', ['screen' => 'pharmacies']],
            [190, 'content', 'Article signalé 3 fois', '« Les plantes qui remplacent les antibiotiques »', ['screen' => 'content']],
            [240, 'garde', 'Planning de garde de janvier non publié', 'Il doit être publié avant le 1er janvier', ['screen' => 'garde']],
            [60 * 20, 'orgs', 'Organisme déclaré · MUTUELLE DES ENSEIGNANTS', 'À valider avant qu’il soit proposé à tous', ['screen' => 'organismes']],
            [60 * 21, 'treso', 'Virement demandé', '60 000 F · par l’équipe finance', ['screen' => 'treasury']],
            [60 * 24, 'kyc', 'Complément reçu · Pharmacie Azur Kouté', '1 pièce envoyée', ['screen' => 'kyc', 'ref' => 'OFF-0279']],
            [60 * 28, 'recl', 'Message du site · Konan Rachel', 'Question sur les abonnements', ['screen' => 'contact-messages']],
        ];
        $rows = [];
        foreach (Admin::where('status', 'active')->get() as $admin) {
            foreach ($events as $i => [$minutes, $category, $title, $sub, $link]) {
                if (! $admin->canRead(AdminNotifier::CATEGORIES[$category]['module'])) {
                    continue;
                }
                $at = now()->subMinutes($minutes);
                $rows[] = ['id' => (string) Str::uuid(), 'type' => "admin.{$category}", 'notifiable_type' => $admin->getMorphClass(), 'notifiable_id' => $admin->id,
                    'data' => json_encode(compact('category', 'title', 'sub', 'link'), JSON_UNESCAPED_UNICODE), 'read_at' => $minutes > 600 || $i === 4 ? $at->copy()->addMinutes(30) : null,
                    'created_at' => $at, 'updated_at' => $at];
            }
        }
        DB::table('notifications')->insert($rows);
    }

    /** Messages du formulaire de contact du site. */
    private function contactMessages(): void
    {
        // Références au format réel (CT-AAMM-NNNNN), réservées à la démo : 99901 et suivantes.
        $refs = array_map(fn ($i) => 'CT-'.now()->format('ym').'-'.(99901 + $i), range(0, 3));
        ContactMessage::where('ref', 'like', 'CT-DEMO%')->orWhereIn('ref', $refs)->delete();
        $aicha = Admin::where('email', 'aicha.koffi@rapidpharma.ci')->first() ?? Admin::first();
        $list = [
            ['Koffi Brou', '0707112233', 'pharmacie', 'Bonjour, je suis titulaire à Abobo et je voudrais inscrire mon officine. Quels documents faut-il préparer ?', 'new', null, 2],
            ['Mariam Coulibaly', 'mariam.coulibaly@example.ci', 'patient', 'L’application ne trouve aucune pharmacie de garde près de chez moi à Bingerville le dimanche.', 'new', null, 7],
            ['Assurance Santé Plus', 'partenariats@example.ci', 'partenaire', 'Nous souhaitons discuter d’un partenariat pour que nos assurés voient les pharmacies qui acceptent nos bons.', 'in_progress', $aicha, 30],
            ['Jean Yao', '0102030405', 'autre', 'Est-ce que l’application est disponible sur iPhone ?', 'done', $aicha, 70],
        ];
        foreach ($list as $i => [$name, $contact, $profile, $message, $status, $admin, $hours]) {
            $at = now()->subHours($hours);
            ContactMessage::create(['ref' => $refs[$i], 'name' => $name, 'contact' => $contact, 'profile' => $profile, 'message' => $message,
                'status' => $status, 'assigned_to' => $admin?->id, 'note' => $status === 'done' ? 'Réponse donnée par téléphone.' : null,
                'handled_at' => $status === 'done' ? $at->copy()->addHours(3) : null, 'created_at' => $at, 'updated_at' => $at]);
        }
    }

    private const ARTICLES = [
        [0, 'Paludisme : reconnaître les signes chez l’enfant', 'conseil', 'published', 214, 0, 2],
        [6, 'Bien conserver son insuline pendant la saison chaude', 'astuce', 'published', 96, 0, 3],
        [1, 'Les plantes qui remplacent les antibiotiques', 'conseil', 'reported', 41, 3, 4],
        [3, 'Hydratation et diarrhée : la recette du SRO maison', 'astuce', 'review', 0, 0, 1],
        [5, 'Hypertension : pourquoi ne pas arrêter son traitement', 'conseil', 'published', 188, 0, 8],
        [2, 'Moustiquaires : bien les utiliser pendant la saison des pluies', 'astuce', 'published', 57, 0, 12],
    ];

    /** Conseils et astuces des pharmacies, à différents stades de relecture. */
    private function articles(array $pharmacies): void
    {
        foreach (self::ARTICLES as [$p, $title, $type, $status, $shares, $reports, $days]) {
            $ph = $pharmacies[$p];
            $at = now()->subDays($days)->setTime(9, 30);
            Article::updateOrCreate(['title' => $title], ['pharmacy_id' => $ph->id, 'author' => $ph->titulaire, 'type' => $type, 'status' => $status,
                'body' => "{$title}.\n\nCe conseil est rédigé par l’équipe de la {$ph->name}. Demandez toujours l’avis de votre pharmacien ou de votre médecin avant de modifier un traitement.",
                'shares' => $shares, 'reports' => $reports, 'views' => $shares * 6, 'theme' => $type === 'conseil' ? 'prevention' : 'quotidien',
                'published_at' => $status === 'review' ? null : $at, 'created_at' => $at->copy()->subHours(3), 'updated_at' => $at]);
        }
    }

    /** Tickets de support : demandes de patients et de pharmacies, à différents stades. */
    private function tickets(array $pharmacies, array $clients): void
    {
        Ticket::where('ref', 'like', 'TK-DEMO%')->delete();
        $admins = Admin::orderBy('id')->get();
        $aicha = $admins->firstWhere('email', 'aicha.koffi@rapidpharma.ci') ?? $admins->first();
        $other = $admins->firstWhere('id', '!=', $aicha->id) ?? $aicha;
        $paidSearch = fn (Client $c) => Search::where('client_id', $c->id)->where('cost', '>', 0)->whereIn('status', ['no_answer', 'answered'])->latest('id')->value('ref');
        $list = [
            ['client', $clients[4], 'Aucune réponse à ma recherche d’insuline', 'recredit', 'haute', 'new', null, 1, 'search',
                'Bonjour, j’ai lancé une recherche d’insuline hier soir et aucune pharmacie n’a répondu. Les 100 F ont été débités. Pouvez-vous me rembourser ?'],
            ['client', $clients[5], 'Officine affichée disponible, produit absent sur place', 'signalement', 'haute', 'in_progress', $other, 3, null,
                'La pharmacie avait répondu « tout disponible » mais sur place ils n’avaient plus le produit. J’ai perdu mon déplacement.'],
            ['client', $clients[2], 'Abonnement débité deux fois', 'paiement', 'normale', 'waiting', $aicha, 26, null,
                'Mon abonnement mensuel a été débité deux fois ce mois-ci sur Orange Money.'],
            ['pharmacy', $pharmacies[4], 'Code remis non reconnu par l’application', 'technique', 'haute', 'new', null, 50, null,
                'Un patient nous dit que le code que nous lui avons remis n’est pas accepté par l’application.'],
            ['pharmacy', $pharmacies[3], 'Box désactivée, demande de réactivation', 'box', 'normale', 'in_progress', $aicha, 28, null,
                'Notre box de collecte a été désactivée après la collecte. Pouvez-vous la réactiver ?'],
            ['client', $clients[8], 'Recherche Doliprane sans réponse', 'recredit', 'normale', 'new', null, 30, 'search',
                'Ma recherche de Doliprane n’a eu aucune réponse, je voudrais être remboursée.'],
            ['client', $clients[0], 'Changer mon numéro de téléphone', 'autre', 'basse', 'closed', $aicha, 96, null,
                'Je change de numéro, comment garder mon compte ?'],
        ];
        foreach ($list as $i => [$origin, $who, $subject, $cat, $prio, $status, $admin, $hours, $link, $body]) {
            $at = now()->subHours($hours);
            $t = Ticket::create(['ref' => sprintf('TK-DEMO-%03d', $i + 1), 'origin' => $origin, 'requester_id' => $who->id, 'subject' => $subject, 'category' => $cat,
                'priority' => $prio, 'status' => $status, 'assigned_to' => $admin?->id, 'linked_ref' => $link ? $paidSearch($who) : null,
                'close_reason' => $status === 'closed' ? 'Résolu' : null, 'first_response_at' => $admin ? $at->copy()->addMinutes(40 + $i * 35) : null,
                'closed_at' => $status === 'closed' ? $at->copy()->addHours(5) : null, 'created_at' => $at, 'updated_at' => $admin ? $at->copy()->addMinutes(40 + $i * 35) : $at]);
            $t->messages()->create(['kind' => 'requester', 'body' => $body, 'created_at' => $at, 'updated_at' => $at]);
            if ($admin) {
                $t->messages()->create(['kind' => 'admin', 'admin_id' => $admin->id, 'body' => 'Bonjour, merci pour votre message. Nous vérifions et revenons vers vous rapidement.',
                    'created_at' => $at->copy()->addMinutes(40 + $i * 35), 'updated_at' => $at->copy()->addMinutes(40 + $i * 35)]);
            }
            if ($status === 'in_progress') {
                $t->messages()->create(['kind' => 'note', 'admin_id' => $admin->id, 'body' => 'Vérifier avec l’officine avant de répondre.', 'created_at' => $at->copy()->addHour(), 'updated_at' => $at->copy()->addHour()]);
            }
        }
    }

    private const MEDS = [['Metformine', 'comprimé', '850', 'mg'], ['Amlodipine', 'comprimé', '5', 'mg'], ['Ventoline', 'inhalateur', '100', 'µg'], ['Levothyrox', 'comprimé', '75', 'µg']];

    private const CABINET = [['Doliprane', 'comprimé', '1000', 'mg'], ['Augmentin', 'comprimé', '1', 'g'], ['Coartem', 'comprimé', '80/480', 'mg'], ['Ibuprofène', 'comprimé', '400', 'mg'],
        ['Smecta', 'sachet', '3', 'g'], ['Efferalgan', 'comprimé', '500', 'mg'], ['Insuline Lantus', 'stylo', '100', 'UI/ml'], ['Vitamine C', 'comprimé', '500', 'mg']];

    /** Espace santé des abonnés annuels : rappels et prises des 30 derniers jours, rendez-vous du mois, boîte à pharmacie. */
    private function health(array $clients): void
    {
        $today = CarbonImmutable::today();
        $annual = array_values(array_filter($clients, fn (Client $c) => $c->subscriptions()->where('status', 'active')->where('plan', 'annuel')->exists()));
        foreach ($annual as $i => $client) {
            $client->medications()->delete();
            $client->appointments()->delete();
            $client->cabinetItems()->delete();
            mt_srand(100 + $i);
            foreach ([self::MEDS[$i % 4], self::MEDS[($i + 1) % 4]] as $k => [$name, $form, $dosage, $unit]) {
                $med = $client->medications()->create(['name' => $name, 'form' => $form, 'dosage' => $dosage, 'dosage_unit' => $unit, 'frequency' => 'daily',
                    'times' => $k ? ['08:00'] : ['08:00', '20:00'], 'dose' => 1, 'stock' => 30, 'starts_on' => $today->subDays(45), 'created_at' => $today->subDays(45)]);
                for ($d = 30; $d >= 1; $d--) {
                    foreach ($med->slots($today->subDays($d)) as $slot) {
                        $r = mt_rand(1, 100);
                        if ($r <= 87) {
                            $med->intakes()->create(['scheduled_at' => $slot, 'status' => 'taken']);
                        } elseif ($r <= 94) {
                            $med->intakes()->create(['scheduled_at' => $slot, 'status' => 'skipped']);
                        }
                    }
                }
            }
            for ($k = 0; $k < 5; $k++) {
                $at = $today->startOfMonth()->addDays(mt_rand(0, $today->daysInMonth - 1))->setTime(mt_rand(8, 16), 0);
                $client->appointments()->create(['type' => ['consultation', 'retrait_examen', 'vaccination'][$k % 3], 'reason' => 'Suivi', 'facility' => 'CHU de Cocody',
                    'scheduled_at' => $at, 'remind_at' => $at->subDay(), 'reminded_at' => $at->subDay()->isPast() ? $at->subDay() : null, 'cancelled_at' => $k === 4 && $i % 2 ? $at->subDays(2) : null]);
            }
            foreach (self::CABINET as $k => [$name, $form, $dosage, $unit]) {
                $expires = $today->addDays([-40, -9, 12, 25, 60, 200, 300, 420][($k + $i) % 8])->endOfMonth();
                $client->cabinetItems()->create(['name' => $name, 'form' => $form, 'dosage' => $dosage, 'dosage_unit' => $unit, 'quantity' => 1 + $k % 2,
                    'expires_on' => $expires, 'alert_on' => $expires->subDays(30), 'alerted_at' => $expires->subDays(30)->isPast() ? $expires->subDays(30)->max($today->startOfMonth()) : null]);
            }
        }
        mt_srand();
    }

    /** Abonnements échus le mois dernier (renouvelés ou non) et un abonnement qui arrive à échéance cette semaine. */
    private function pastSubscriptions(array $clients): void
    {
        $lastMonth = CarbonImmutable::today()->subMonthNoOverflow();
        foreach (array_slice($clients, 0, 8) as $i => $client) {
            $client->subscriptions()->where('status', '!=', 'active')->delete();
            $end = $lastMonth->startOfMonth()->addDays(3 + $i * 3);
            $client->subscriptions()->create(['plan' => 'mensuel', 'price' => 500, 'starts_at' => $end->subMonthNoOverflow()->addDay(), 'ends_at' => $end, 'status' => 'expired',
                'created_at' => $end->subMonthNoOverflow(), 'updated_at' => $end]);
        }
        $current = $clients[2]->subscriptions()->where('status', 'active')->latest('ends_at')->first();
        $current?->update(['ends_at' => CarbonImmutable::today()->addDays(4)]);
    }

    /** Plannings publiés du mois dernier et du mois en cours, 3 officines par semaine, et deux modifications. */
    private function gardes(array $pharmacies): void
    {
        $service = app(GardePlanningService::class);
        $admin = Admin::where('email', 'aicha.koffi@rapidpharma.ci')->first() ?? Admin::first();
        $active = collect($pharmacies)->filter(fn (Pharmacy $p) => $p->status === 'active')->values();
        foreach ([now()->subMonth(), now()] as $m => $date) {
            $month = $date->format('Y-m');
            AuditLog::where('target', $month)->where('action', 'like', 'Garde%')->delete();
            GardePlanning::where('month', $month)->delete();
            $weeks = $service->weeks($month)->mapWithKeys(fn ($start, $i) => [$start->toDateString() => collect(range(0, 2))->map(fn ($k) => $active[($i * 3 + $k + $m * 2) % $active->count()]->code)->all()]);
            GardePlanning::create(['month' => $month]); // brouillon, puis publié sans notifier
            $planning = GardePlanning::where('month', $month)->first();
            foreach ($weeks as $day => $codes) {
                foreach ($codes as $code) {
                    $start = CarbonImmutable::parse($day)->setTime(8, 0);
                    $planning->shifts()->create(['pharmacy_id' => Pharmacy::where('code', $code)->value('id'), 'starts_at' => $start, 'ends_at' => $start->addWeek()]);
                }
            }
            $planning->update(['status' => 'published', 'published_at' => $date->copy()->startOfMonth()->subDays(2)]);
        }
        $month = now()->format('Y-m');
        $first = $service->weeks($month)->first()->toDateString();
        AuditLog::create(['admin_id' => $admin->id, 'action' => 'Garde modifiée', 'target' => $month, 'ip' => '127.0.0.1', 'created_at' => now()->subDays(6),
            'meta' => ['week' => $first, 'added' => [$active[4]->name], 'removed' => [$active[1]->name], 'reason' => 'Fermeture exceptionnelle pour travaux']]);
        AuditLog::create(['admin_id' => $admin->id, 'action' => 'Garde modifiée', 'target' => $month, 'ip' => '127.0.0.1', 'created_at' => now()->subDays(9),
            'meta' => ['week' => $first, 'added' => [$active[6]->name], 'reason' => 'Renfort demandé par l’association']]);
    }

    /** Box de collecte : [index de la pharmacie, produits en attente, statut, emplacement] */
    private const BOXES = [
        [0, 22, 'active', 'À gauche du comptoir, à côté de la caisse. Box verte 40 L.'],
        [3, 14, 'active', 'Dans l’entrée, sous l’affiche de prévention.'],
        [2, 38, 'active', 'Derrière le comptoir de délivrance, à demander au pharmacien.'],
        [5, 3, 'active', 'À droite de la porte d’entrée.'],
        [6, 9, 'inactive', 'Près du rayon parapharmacie. Box retirée pour travaux.'],
    ];

    private const PRODUCTS = ['Doliprane 1000 mg', 'Amoxicilline 500 mg', 'Efferalgan 500 mg', 'Augmentin 1 g', 'Smecta', 'Spasfon', 'Coartem 80/480', 'Ventoline', 'Maalox', 'Vogalène'];

    /** @param  list<Pharmacy>  $pharmacies  @param  list<Client>  $clients */
    private function boxes(array $pharmacies, array $clients): void
    {
        foreach (self::BOXES as [$i, $fill, $status, $description]) {
            $pharmacy = $pharmacies[$i];
            $code = 'BX-'.Str::after($pharmacy->code, '-');
            $box = CollectionBox::updateOrCreate(['pharmacy_id' => $pharmacy->id], [
                'code' => $code, 'qr_payload' => "RAPIDPHARMA-BOX-{$code}", 'capacity' => 40, 'fill' => $fill, 'status' => $status,
                'description' => $description, 'installed_at' => now()->subDays(60 - $i), 'last_collected_at' => now()->subDays(18 + $i),
            ]);
            $box->deposits()->delete();
            $box->collections()->delete();
            $box->collections()->create(['items' => 30 + $i * 3, 'collected_by_type' => 'admin', 'collected_by_id' => Admin::value('id'), 'collected_at' => $box->last_collected_at]);
            for ($left = $fill, $n = 0; $left > 0; $n++) {
                $count = min($left, mt_rand(2, 6));
                $left -= $count;
                $deposit = $box->deposits()->create(['client_id' => $clients[($i + $n * 3) % count($clients)]->id, 'scanned_at' => now()->subDays(16 - $n * 2)->subHours(mt_rand(1, 9))]);
                for ($k = 0; $k < $count; $k++) {
                    $deposit->items()->create(['product' => self::PRODUCTS[($n * 3 + $k + $i) % count(self::PRODUCTS)], 'quantity' => mt_rand(1, 3).' boîte(s)',
                        'state' => mt_rand(0, 3) ? 'expired' : 'soon', 'expiry_date' => now()->subDays(mt_rand(-40, 200))]);
                }
            }
        }
    }

    /** Dossiers d'inscription : [code, nom, quartier, titulaire, n° Ordre, autorisation, téléphone, e-mail, statut, jours depuis le dépôt, motif] */
    private const APPLICATIONS = [
        ['OFF-0287', 'Pharmacie Keneya', 'Selmer', 'Dr Coulibaly Mariam', 'CI-ORD-PH-2291', 'AO/MSHP/2019/0447', '0721634805', 'contact@pharmacie-keneya.ci', 'pending', 3, null],
        ['OFF-0285', 'Pharmacie Bel Air', 'Niangon Nord', 'Dr Adou Hervé', 'CI-ORD-PH-1874', 'AO/MSHP/2016/0312', '0537921466', 'belair.yop@gmail.com', 'pending', 4, null],
        ['OFF-0281', 'Pharmacie Lem', 'Gesco', 'Dr Tanoh Ange', 'CI-ORD-PH-3012', 'AO/MSHP/2024/0981', '0163047218', 'pharmalem@yahoo.fr', 'pending', 5, null],
        ['OFF-0278', 'Pharmacie Les Élias', 'Kouté', 'Dr Kouamé Élise', 'CI-ORD-PH-2740', 'AO/MSHP/2021/0655', '0758302214', null, 'pending', 6, null],
        ['OFF-0277', 'Pharmacie Saint André', 'Sideci', 'Dr Brou Félix', 'CI-ORD-PH-1688', 'AO/MSHP/2015/0204', '0546617732', null, 'pending', 6, null],
        ['OFF-0276', 'Pharmacie du Lagon', 'Azito', 'Dr Sangaré Aïssata', 'CI-ORD-PH-2511', 'AO/MSHP/2020/0533', '0703338142', null, 'pending', 7, null],
        ['OFF-0279', 'Pharmacie Azur Kouté', 'Kouté', 'Dr Gbané Lassina', 'CI-ORD-PH-2805', 'AO/MSHP/2022/0712', '0177420961', null, 'more', 9, 'La photo de la façade est floue : merci d’en envoyer une nouvelle, enseigne visible.'],
        ['OFF-0270', 'Pharmacie Bonne Espérance', 'Banco 2', 'Dr Yéo Nanga', 'CI-ORD-PH-2399', 'AO/MSHP/2019/0478', '0599014423', null, 'more', 12, 'L’autorisation d’ouverture envoyée est expirée.'],
        ['OFF-0264', 'Pharmacie Horizon', 'Andokoi', 'Dr Kra Ange', 'CI-ORD-PH-9999', 'AO/MSHP/2011/0001', '0144120077', null, 'rejected', 20, 'Le numéro d’autorisation ne correspond à aucune officine.'],
    ];

    private function applications(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        foreach (self::APPLICATIONS as [$code, $name, $quartier, $titulaire, $ordre, $agrement, $phone, $email, $status, $days, $note]) {
            $p = Pharmacy::updateOrCreate(['code' => $code], [
                'name' => $name, 'commune' => 'Yopougon', 'quartier' => $quartier, 'address' => "Yopougon {$quartier}", 'lat' => 5.34 + mt_rand(-20, 20) / 1000, 'lng' => -4.08 + mt_rand(-20, 20) / 1000,
                'phone' => $phone, 'email' => $email, 'titulaire' => $titulaire, 'titulaire_ordre' => $ordre, 'agrement' => $agrement, 'status' => $status, 'review_note' => $note,
                'hours' => ['lun' => ['open' => '08:00', 'close' => '21:00'], 'sam' => ['open' => '08:00', 'close' => '21:00'], 'dim' => null],
                'created_at' => now()->subDays($days), 'terms_accepted_at' => now()->subDays($days),
            ]);
            PharmacyUser::updateOrCreate(['phone' => '08'.substr($phone, 2)], ['pharmacy_id' => $p->id, 'name' => $titulaire, 'email' => $email, 'role' => 'titulaire', 'rights' => []]);
            // Pièce d'identité et RCCM : facultatifs à l'inscription, envoyés par une partie des officines.
            $n = (int) substr($code, -2);
            $types = ['autorisation', 'carte_ordre', 'facade', ...($n % 2 ? ['identite'] : []), ...($n % 3 ? ['rccm'] : [])];
            $p->update(['rccm' => $n % 3 ? sprintf('CI-ABJ-%d-B-%05d', 2010 + $n % 14, 10000 + $n * 137) : null]);
            foreach ($types as $type) {
                $path = "kyc/demo/{$code}-{$type}.png";
                Storage::put($path, $png);
                $p->documents()->updateOrCreate(['type' => $type], ['path' => $path, 'note' => null, 'check' => $status === 'rejected' && $type === 'autorisation' ? 'ko' : 'pending']);
            }
            if ($code === 'OFF-0279') { // complément demandé : façade floue, RCCM réclamé
                $p->documents()->where('type', 'facade')->update(['check' => 'ko', 'note' => 'Photo floue : enseigne illisible.']);
                $p->documents()->updateOrCreate(['type' => 'rccm'], ['path' => null, 'check' => 'ko', 'note' => 'Extrait du registre du commerce de moins de 3 mois.']);
            }
        }
    }

    private const ASSISTANTS = ['Kouamé Didier', 'Yao Clarisse', 'Bamba Ismaël', 'Gnahoré Estelle', 'Touré Adama', 'Ehui Prisca'];

    /** @return list<Pharmacy> */
    private function pharmacies(): array
    {
        $list = [];
        foreach (self::PHARMACIES as $i => [$code, $name, $quartier, $titulaire, $phone, $status, $streak, $lat, $lng]) {
            $p = Pharmacy::updateOrCreate(['code' => $code], [
                'name' => $name, 'commune' => 'Yopougon', 'quartier' => $quartier, 'address' => "Yopougon {$quartier}", 'lat' => $lat, 'lng' => $lng,
                'phone' => $phone, 'titulaire' => $titulaire, 'status' => $status, 'unanswered_streak' => $streak,
                'email' => Str::slug(Str::after($name, 'Pharmacie ')).'@pharma.ci', 'agrement' => sprintf('AO/MSHP/%d/%04d', 2012 + $i % 10, 300 + $i * 17),
                'hours' => ['lun' => ['open' => '08:00', 'close' => '21:00'], 'sam' => ['open' => '08:00', 'close' => '21:00'], 'dim' => null],
                'validated_at' => now()->subDays(70 - $i * 2), 'created_at' => now()->subDays(72 - $i * 2),
            ]);
            PharmacyUser::updateOrCreate(['phone' => '09'.substr($phone, 2)], ['pharmacy_id' => $p->id, 'name' => $titulaire, 'role' => 'titulaire', 'rights' => [], 'last_login_at' => now()->subMinutes(20 + $i * 97)]);
            if ($i % 3 !== 2) {
                PharmacyUser::updateOrCreate(['phone' => '03'.substr($phone, 2)], ['pharmacy_id' => $p->id, 'name' => self::ASSISTANTS[$i % count(self::ASSISTANTS)], 'role' => 'assistant',
                    'rights' => ['reply', 'retrait', 'chat'], 'active' => $i % 5 !== 4, 'last_login_at' => now()->subHours(1 + $i * 5)]);
            }
            $p->organismes()->sync(Organisme::orderBy('id')->skip($i % 3)->take(3 + $i % 5)->pluck('id'));
            $list[] = $p;
        }

        return $list;
    }

    /** @return list<Client> */
    private function clients(): array
    {
        $list = [];
        foreach (self::CLIENTS as $i => [$nom, $prenoms, $phone, $plan, $wallet, $status]) {
            $c = Client::updateOrCreate(['phone' => $phone], [
                'public_id' => 'RP-'.(48211 + $i * 37), 'nom' => $nom, 'prenoms' => $prenoms, 'wallet' => $wallet, 'status' => $status,
                'terms_accepted_at' => now()->subDays(60 - $i), 'created_at' => now()->subDays(60 - $i * 3),
            ]);
            if ($plan && ! $c->subscriptions()->where('status', 'active')->exists()) {
                $start = CarbonImmutable::today()->subDays(10 + $i);
                $c->subscriptions()->create(['plan' => $plan, 'price' => self::PRICES[$plan], 'starts_at' => $start,
                    'ends_at' => $start->addMonths(['mensuel' => 1, 'trimestriel' => 3, 'annuel' => 12][$plan]), 'status' => 'active']);
            }
            $list[] = $c;
        }

        return $list;
    }

    /** Un mois de recherches : codes remis, diffusion aux officines voisines, réponses avec leur délai. */
    private function searches(array $pharmacies, array $clients): void
    {
        $old = Search::where('ref', 'like', 'RQ-DEMO%')->pluck('id');
        DB::table('search_responses')->whereIn('search_id', $old)->delete();
        DB::table('search_dispatches')->whereIn('search_id', $old)->delete();
        $codes = Search::whereIn('id', $old)->pluck('search_code_id');
        Search::whereIn('id', $old)->delete();
        SearchCode::whereIn('id', $codes)->delete();
        WalletTransaction::where('reference', 'like', 'RQ-DEMO%')->delete();

        $n = 0;
        $now = CarbonImmutable::now();
        for ($day = 29; $day >= 0; $day--) {
            $date = $now->startOfDay()->subDays($day);
            $count = ($date->isWeekend() ? 5 : 9) + mt_rand(0, 4);
            for ($k = 0; $k < $count; $k++) {
                $at = $date->addHours(mt_rand(7, 20))->addMinutes(mt_rand(0, 59));
                if ($at->isFuture()) {
                    continue;
                }
                $client = $clients[mt_rand(0, count($clients) - 1)];
                $issuer = $pharmacies[mt_rand(0, count($pharmacies) - 1)];
                $code = SearchCode::create(['code' => strtoupper(Str::random(3)).' '.strtoupper(Str::random(3)), 'pharmacy_id' => $issuer->id, 'channel' => 'comptoir',
                    'client_id' => $client->id, 'issued_at' => $at->subMinutes(30), 'expires_at' => $at->addDay(), 'used_at' => $at]);
                $targets = collect($pharmacies)->where('status', 'active')->shuffle()->take(mt_rand(2, 4));
                $answers = [];
                $silent = mt_rand(0, 100) < 7; // une recherche sur quinze reste sans réponse
                foreach ($silent ? [] : $targets as $p) {
                    $rate = collect(self::PHARMACIES)->firstWhere(0, $p->code)[9];
                    if (mt_rand(0, 100) / 100 < $rate) {
                        $answers[$p->id] = mt_rand(120, $rate > .8 ? 600 : 1500);
                    }
                }
                $ref = sprintf('RQ-DEMO-%04d', ++$n);
                $cost = $client->activeSubscription() ? 0 : 100;
                // La toute dernière recherche est encore en diffusion ; sans réponse, une recherche payante est recréditée.
                $live = $day === 0 && $at->addMinutes(30)->isFuture();
                $status = $live ? 'diffusing' : ($answers ? (mt_rand(0, 3) === 0 ? 'reserved' : 'answered') : ($cost ? 'recredited' : 'no_answer'));
                $s = Search::create(['ref' => $ref, 'client_id' => $client->id, 'search_code_id' => $code->id, 'mode' => ['ordonnance', 'photo', 'liste'][mt_rand(0, 2)],
                    'products' => [['n' => 'Amoxicilline 500 mg', 'q' => 1]], 'lat' => $issuer->lat, 'lng' => $issuer->lng, 'cost' => $cost,
                    'status' => $status, 'zone_label' => 'Domicile · Yopougon', 'closes_at' => $at->addMinutes(30), 'ended_at' => $live ? null : $at->addMinutes(30),
                    'created_at' => $at, 'updated_at' => $at]);
                foreach ($targets as $p) {
                    $s->dispatches()->create(['pharmacy_id' => $p->id, 'distance_km' => mt_rand(3, 30) / 10, 'state' => isset($answers[$p->id]) ? 'answered' : 'expired', 'created_at' => $at, 'updated_at' => $at]);
                }
                foreach ($answers as $pid => $secs) {
                    $s->responses()->create(['pharmacy_id' => $pid, 'kind' => mt_rand(0, 4) ? 'all' : 'partial', 'lines' => [['n' => 'Amoxicilline 500 mg', 'q' => 1, 'unit_price' => 1850]],
                        'total' => 1850, 'answer_seconds' => $secs, 'created_at' => $at->addSeconds($secs), 'updated_at' => $at->addSeconds($secs)]);
                }
                if ($s->cost) {
                    WalletTransaction::create(['client_id' => $client->id, 'type' => 'search', 'amount' => -100, 'reference' => $ref, 'created_at' => $at, 'updated_at' => $at]);
                    if ($status === 'recredited') {
                        WalletTransaction::create(['client_id' => $client->id, 'type' => 'recredit', 'amount' => 100, 'reference' => $ref, 'created_at' => $at->addMinutes(30), 'updated_at' => $at->addMinutes(30)]);
                    }
                }
            }
        }
        // Une recherche toujours en diffusion, lancée il y a quelques minutes.
        $live = Search::where('ref', 'like', 'RQ-DEMO%')->latest('id')->first();
        if ($live) {
            WalletTransaction::where('type', 'recredit')->where('reference', $live->ref)->delete();
            $at = $now->subMinutes(6);
            $live->responses()->delete();
            $live->dispatches()->update(['state' => 'new', 'created_at' => $at]);
            $live->update(['status' => 'diffusing', 'created_at' => $at, 'closes_at' => $at->addMinutes(30), 'ended_at' => null]);
            $live->code->update(['issued_at' => $at->subMinutes(10), 'used_at' => $at]);
        }
    }

    /** Recharges du porte-monnaie et souscriptions d'abonnement payées par mobile money. */
    private function payments(array $clients): void
    {
        Payment::where('ref', 'like', 'PAY-DEMO%')->delete();
        $n = 0;
        $now = CarbonImmutable::now();
        for ($day = 179; $day >= 0; $day--) {
            // L'activité croît depuis le lancement, il y a six mois.
            for ($k = 0, $count = mt_rand(1, 3) + intdiv(180 - $day, 60); $k < $count; $k++) {
                $at = $now->startOfDay()->subDays($day)->addHours(mt_rand(7, 21))->addMinutes(mt_rand(0, 59));
                if ($at->isFuture()) {
                    continue;
                }
                $client = $clients[mt_rand(0, count($clients) - 1)];
                $plan = mt_rand(0, 2) === 0 ? array_rand(self::PRICES) : null;
                $status = ['success', 'success', 'success', 'success', 'success', 'success', 'pending', 'failed'][mt_rand(0, 7)];
                if ($status === 'pending' && $day > 0) {
                    $status = 'failed'; // un paiement reste en attente quelques minutes, pas des jours
                }
                Payment::create(['ref' => sprintf('PAY-DEMO-%05d', ++$n), 'client_id' => $client->id, 'purpose' => $plan ? 'subscription' : 'recharge', 'plan' => $plan,
                    'method' => self::METHODS[mt_rand(0, 3)], 'amount' => $plan ? self::PRICES[$plan] : [500, 1000, 2000][mt_rand(0, 2)], 'status' => $status,
                    'phone' => $client->phone, 'failure_reason' => $status === 'failed' ? 'Solde insuffisant' : null,
                    'paid_at' => $status === 'success' ? $at : null, 'created_at' => $at, 'updated_at' => $at]);
            }
        }
    }
}
