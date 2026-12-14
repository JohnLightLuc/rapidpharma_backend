<?php

namespace Database\Seeders;

use App\Models\Article;
use App\Models\Client;
use App\Models\CollectionBox;
use App\Models\Conversation;
use App\Models\GardePlanning;
use App\Models\Organisme;
use App\Models\Payment;
use App\Models\Pharmacy;
use App\Models\PharmacyActivity;
use App\Models\PharmacyUser;
use App\Models\Reservation;
use App\Models\Search;
use App\Models\SearchCode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Espace pharmacie de démonstration : la Pharmacie Les Flamboyants (OFF-0102) avec les données du design de référence.
 * Locale seulement ; appelé par DemoSeeder. Relancer le seeder remplace ces données.
 */
class PharmacySpaceSeeder extends Seeder
{
    private Pharmacy $pharmacy;

    /** @var array<string, PharmacyUser> */
    private array $team = [];

    /** @var list<Client> */
    private array $clients;

    private CarbonImmutable $now;

    public function run(): void
    {
        $this->pharmacy = Pharmacy::where('code', 'OFF-0102')->first() ?? Pharmacy::where('status', 'active')->firstOrFail();
        $this->clients = Client::where('status', 'active')->orderBy('id')->take(6)->get()->all();
        $this->now = CarbonImmutable::now();
        if (count($this->clients) < 4) {
            return;
        }

        $this->clean();
        $this->profile();
        $this->team();
        $this->codes();
        $this->requests();
        $this->reservations();
        $this->conversations();
        $this->articles();
        $this->box();
        $this->journal();
        $this->notifications();
        $this->gardes();
    }

    /** Cloche de l'en-tête : les dernières alertes de l'équipe. */
    /** Une garde le mois dernier et une en cours, dans les plannings publiés par la démo. */
    private function gardes(): void
    {
        $this->pharmacy->gardeShifts()->delete();
        foreach ([[$this->now->subMonthNoOverflow(), 7], [$this->now, -2]] as [$date, $offset]) {
            $planning = GardePlanning::where('month', $date->format('Y-m'))->first();
            $start = $this->now->startOfDay()->addDays($offset)->setTime(8, 0);
            if ($date->month !== $this->now->month) {
                $start = $date->startOfMonth()->addDays(6)->setTime(8, 0);
            }
            $planning?->shifts()->create(['pharmacy_id' => $this->pharmacy->id, 'starts_at' => $start, 'ends_at' => $start->addWeek()]);
        }
    }

    private function notifications(): void
    {
        $list = [
            ['request.new', 'Nouvelle requête', 'Doliprane 1000 mg · 1,2 km', 1, null],
            ['request.new', 'Nouvelle requête', 'Ordonnance · MUGEFCI · 650 m', 4, null],
            ['reservation.new', 'Mise de côté à confirmer', 'RX7 K49 · Amoxicilline 500 mg, Paracétamol 1 g', 2, null],
            ['conversation.message', 'Nouveau message', 'Patient · 07 •• •• 56 · Doliprane 1000 mg', 9, null],
            ['garde.planned', 'Planning de garde publié', 'Consultez vos gardes du mois prochain.', 60 * 26, true],
        ];
        foreach (array_filter($this->team) as $member) {
            $member->notifications()->delete();
            foreach ($list as [$type, $title, $body, $minutes, $read]) {
                $member->notifications()->create(['id' => (string) Str::uuid(), 'type' => $type, 'data' => compact('title', 'body'),
                    'read_at' => $read ? $this->now : null, 'created_at' => $this->now->subMinutes($minutes), 'updated_at' => $this->now->subMinutes($minutes)]);
            }
        }
    }

    private function clean(): void
    {
        $searches = Search::where('ref', 'like', 'RQ-FLAM%')->pluck('id');
        DB::table('reviews')->whereIn('search_id', $searches)->delete();
        $payments = Reservation::whereIn('search_id', $searches)->pluck('payment_id')->filter();
        Reservation::whereIn('search_id', $searches)->delete();
        Payment::whereIn('id', $payments)->delete();
        DB::table('search_responses')->whereIn('search_id', $searches)->delete();
        DB::table('search_dispatches')->whereIn('search_id', $searches)->delete();
        $codes = Search::whereIn('id', $searches)->pluck('search_code_id');
        Search::whereIn('id', $searches)->delete();
        SearchCode::whereIn('id', $codes)->orWhere(fn ($query) => $query->where('pharmacy_id', $this->pharmacy->id))->delete();
        $conversations = Conversation::where('pharmacy_id', $this->pharmacy->id)->pluck('id');
        DB::table('conversation_messages')->whereIn('conversation_id', $conversations)->delete();
        Conversation::whereIn('id', $conversations)->delete();
        PharmacyActivity::where('pharmacy_id', $this->pharmacy->id)->delete();
    }

    private function profile(): void
    {
        $this->pharmacy->update([
            'phone' => '2723451208', 'mobile' => '0758171619', 'email' => 'flamboyants@pharma.ci', 'landmark' => 'Carrefour de la pharmacie, face à la station',
            'address' => $this->pharmacy->address ?? $this->pharmacy->quartier, 'available' => true, 'agrement' => $this->pharmacy->agrement ?? 'AO/MSHP/2014/0102',
            'hours' => ['lun' => ['open' => '07:30', 'close' => '20:00'], 'mar' => ['open' => '07:30', 'close' => '20:00'], 'mer' => ['open' => '07:30', 'close' => '20:00'],
                'jeu' => ['open' => '07:30', 'close' => '20:00'], 'ven' => ['open' => '07:30', 'close' => '20:00'], 'sam' => ['open' => '07:30', 'close' => '13:00'], 'dim' => null],
            'services' => ['tension', 'glycemie', 'pesee', 'conseil'],
            'organismes_updated_at' => $this->now->subDays(11)->setTime(18, 20),
        ]);
        $this->pharmacy->organismes()->sync(Organisme::where('status', 'ok')->orderBy('id')->take(7)->pluck('id'));
    }

    private function team(): void
    {
        $titulaire = $this->pharmacy->users()->where('role', 'titulaire')->first();
        $titulaire?->update(['job_title' => null, 'last_login_at' => $this->now->subMinutes(4)]);
        $this->team['titulaire'] = $titulaire;
        $this->team['assistante'] = PharmacyUser::withTrashed()->updateOrCreate(['phone' => '0544210987'], [
            'pharmacy_id' => $this->pharmacy->id, 'name' => 'Aminata Traoré', 'role' => 'assistant', 'job_title' => 'Assistante', 'active' => true, 'deleted_at' => null,
            'rights' => ['home', 'reply', 'codes', 'retrait', 'chat', 'art', 'activity', 'box', 'agr'], 'last_login_at' => $this->now->subMinutes(26),
        ]);
        $assistant = $this->pharmacy->users()->where('role', 'assistant')->where('phone', '0544120987')->first();
        $assistant?->update(['job_title' => 'Préparateur en pharmacie', 'rights' => ['home', 'reply', 'codes'], 'last_login_at' => $this->now->subDay()->setTime(16, 2)]);
        $this->team['assistant'] = $assistant ?? $this->team['assistante'];
        $this->pharmacy->update(['organismes_updated_by' => $titulaire?->id]);
    }

    private function code(string $code, CarbonImmutable $at, string $by, ?Client $client = null, bool $used = false): SearchCode
    {
        return SearchCode::create(['code' => $code, 'pharmacy_id' => $this->pharmacy->id, 'channel' => $client ? 'notification' : 'comptoir', 'client_id' => $client?->id,
            'issued_by' => $this->team[$by]?->id, 'issued_at' => $at, 'expires_at' => $at->addDay(), 'used_at' => $used ? $at->addMinutes(20) : null]);
    }

    private function codes(): void
    {
        $this->code('M7Q 52H', $this->now->subDay()->addMinutes(14), 'titulaire');
    }

    /**
     * Recherche diffusée à l'officine.
     *
     * @param  list<array{n: string, q: string}>  $products
     */
    private function search(string $ref, string $code, string $mode, array $products, ?string $organisme, float $km, CarbonImmutable $at, string $status, Client $client, ?string $by = 'titulaire'): Search
    {
        $searchCode = $this->code($code, $at->subMinutes(8), $by ?? 'titulaire', null, $status !== 'diffusing');
        $search = Search::create([
            'ref' => $ref, 'client_id' => $client->id, 'search_code_id' => $searchCode->id, 'mode' => $mode, 'products' => $products,
            'lat' => $this->pharmacy->lat ?? 5.35, 'lng' => $this->pharmacy->lng ?? -4.07, 'cost' => 0, 'status' => $status,
            'with_coverage' => $organisme !== null, 'coverage_kind' => $organisme ? 'assurance' : null, 'organisme_id' => $organisme ? Organisme::where('name', $organisme)->value('id') : null,
            'zone_label' => 'Domicile · '.$this->pharmacy->quartier, 'closes_at' => $at->addMinutes(30), 'ended_at' => $status === 'diffusing' ? null : $at->addMinutes(30),
            'created_at' => $at, 'updated_at' => $at,
        ]);
        $search->dispatches()->create(['pharmacy_id' => $this->pharmacy->id, 'distance_km' => $km, 'state' => $status === 'diffusing' ? 'new' : 'answered', 'created_at' => $at, 'updated_at' => $at]);

        return $search;
    }

    /** @param  list<array{n: string, q: int, available: bool, unit_price: ?int, equivalent: ?string}>  $lines */
    private function answer(Search $search, string $kind, array $lines, int $seconds, string $by): void
    {
        $at = $search->created_at->addSeconds($seconds);
        $total = array_sum(array_map(fn (array $line) => $line['available'] ? $line['q'] * $line['unit_price'] : 0, $lines));
        $search->responses()->create(['pharmacy_id' => $this->pharmacy->id, 'pharmacy_user_id' => $this->team[$by]?->id, 'kind' => $kind, 'lines' => $lines,
            'total' => $total, 'answer_seconds' => $seconds, 'created_at' => $at, 'updated_at' => $at]);
        $search->dispatches()->update(['handled_by' => $this->team[$by]?->id, 'seen_at' => $search->created_at->addSeconds(5)]);
    }

    private function requests(): void
    {
        [$a, $b, $c, $d] = $this->clients;
        $this->search('RQ-FLAM-0001', 'K7P 42Q', 'ordonnance', [['n' => 'Amoxicilline 500 mg', 'q' => '1 boîte'], ['n' => 'Paracétamol 1 g', 'q' => '2 boîtes']], 'MUGEFCI', 0.65, $this->now->subMinutes(4), 'diffusing', $a);
        $this->search('RQ-FLAM-0002', 'B3M 77T', 'photo', [['n' => 'Doliprane 1000 mg', 'q' => '2 boîtes']], null, 1.2, $this->now->subMinutes(1)->subSeconds(35), 'diffusing', $b);
        $done = $this->search('RQ-FLAM-0003', 'H2C 09D', 'photo', [['n' => 'Cystinol', 'q' => '1 boîte']], 'CNAM / CMU', 2.1, $this->now->setTime(8, 50), 'reserved', $c, 'assistante');
        $this->answer($done, 'all', [['n' => 'Cystinol', 'q' => 1, 'available' => true, 'unit_price' => 6200, 'equivalent' => null]], 48, 'assistante');
        $old = $this->search('RQ-FLAM-0004', 'B9X 07K', 'ordonnance', [['n' => 'Augmentin 1 g', 'q' => '1 boîte'], ['n' => 'Doliprane 500 mg', 'q' => '1 boîte']], 'ASCOMA', 1.8, $this->now->subDay()->setTime(8, 19), 'reserved', $d);
        $this->answer($old, 'partial', [['n' => 'Augmentin 1 g', 'q' => 1, 'available' => true, 'unit_price' => 5200, 'equivalent' => null], ['n' => 'Doliprane 500 mg', 'q' => 1, 'available' => false, 'unit_price' => null, 'equivalent' => 'Efferalgan 500 mg']], 71, 'titulaire');
        $none = $this->search('RQ-FLAM-0005', 'P2W 66N', 'liste', [['n' => 'Insuline Lantus', 'q' => '1 stylo']], null, 2.6, $this->now->subDay()->setTime(16, 1), 'answered', $a, 'assistant');
        $this->answer($none, 'none', [['n' => 'Insuline Lantus', 'q' => 1, 'available' => false, 'unit_price' => null, 'equivalent' => null]], 118, 'assistant');
        // Requête à réserver : l'ordonnance servie en partie, mise de côté à confirmer.
        $resa = $this->search('RQ-FLAM-0006', 'R7X 42K', 'ordonnance', [['n' => 'Amoxicilline 500 mg', 'q' => '1 boîte'], ['n' => 'Paracétamol 1 g', 'q' => '2 boîtes']], 'MUGEFCI', 0.65, $this->now->setTime(10, 15)->min($this->now->subMinutes(10)), 'reserved', $a);
        $this->answer($resa, 'all', [['n' => 'Amoxicilline 500 mg', 'q' => 1, 'available' => true, 'unit_price' => 3200, 'equivalent' => null], ['n' => 'Paracétamol 1 g', 'q' => 2, 'available' => true, 'unit_price' => 1200, 'equivalent' => null]], 72, 'titulaire');
    }

    private function reservation(string $ref, string $pickup, string $status, CarbonImmutable $paid, ?string $agent = null, ?string $payment = null): Reservation
    {
        $search = Search::where('ref', $ref)->firstOrFail();
        $response = $search->responses()->firstOrFail();
        $fee = (int) config('rapidpharma.reservation.fee');
        $share = (int) config('rapidpharma.reservation.pharmacy_share');
        $pay = Payment::create(['ref' => 'PAY-'.str_replace(' ', '', $pickup), 'client_id' => $search->client_id, 'purpose' => 'reservation_fee', 'method' => 'wallet', 'amount' => $fee,
            'status' => 'success', 'search_response_id' => $response->id, 'paid_at' => $paid, 'created_at' => $paid, 'updated_at' => $paid]);

        return Reservation::create([
            'search_id' => $search->id, 'search_response_id' => $response->id, 'pharmacy_id' => $this->pharmacy->id, 'client_id' => $search->client_id,
            'pickup_code' => $pickup, 'fee' => $fee, 'fee_pharmacy' => $share, 'fee_platform' => $fee - $share, 'total_counter' => $response->total,
            'paid_at' => $paid, 'expires_at' => $paid->addHours((int) config('rapidpharma.reservation.hold_hours')), 'status' => $status, 'payment_id' => $pay->id,
            'confirmed_at' => $status === 'to_confirm' ? null : $paid->addMinutes(4), 'picked_at' => $status === 'picked' ? $paid->addMinutes(80) : null,
            'picked_by' => $agent ? $this->team[$agent]?->id : null, 'counter_payment' => $payment, 'prescription_checked' => $status === 'picked',
            'created_at' => $paid, 'updated_at' => $paid,
        ]);
    }

    private function reservations(): void
    {
        $this->reservation('RQ-FLAM-0006', 'RX7 K49', 'to_confirm', $this->now->subMinutes(2));
        $this->reservation('RQ-FLAM-0003', 'RQ4 T18', 'to_pickup', $this->now->subHours(3)->subMinutes(22));
        $picked = $this->reservation('RQ-FLAM-0004', 'RB9 X07', 'picked', $this->now->subDay()->setTime(8, 20), 'assistante', 'wave');
        DB::table('reviews')->insert(['client_id' => $picked->client_id, 'search_id' => $picked->search_id, 'reservation_id' => $picked->id, 'pharmacy_id' => $this->pharmacy->id,
            'rating' => 4, 'comment' => 'Produit prêt à mon arrivée, très bien.', 'tags' => json_encode(['Accueil']), 'created_at' => $picked->picked_at->addMinutes(25), 'updated_at' => $picked->picked_at->addMinutes(25)]);
    }

    private function conversations(): void
    {
        [$a, $b] = $this->clients;
        $doli = Article::where('pharmacy_id', $this->pharmacy->id)->where('title', 'like', 'Paracétamol%')->value('id');
        $first = Conversation::create(['pharmacy_id' => $this->pharmacy->id, 'client_id' => $a->id, 'topic' => 'Conseil', 'product' => 'Doliprane 1000 mg', 'article_id' => $doli,
            'status' => 'open', 'unread_pharmacy' => 2, 'last_message_at' => $this->now->setTime(10, 31)->min($this->now), 'created_at' => $this->now->setTime(10, 30)->min($this->now)]);
        $first->messages()->create(['from' => 'client', 'body' => 'Bonjour, puis-je le prendre avec du Fervex ?', 'created_at' => $first->last_message_at, 'updated_at' => $first->last_message_at]);
        $first->messages()->create(['from' => 'client', 'body' => 'Je prends déjà deux comprimés par jour.', 'created_at' => $first->last_message_at, 'updated_at' => $first->last_message_at]);
        $second = Conversation::create(['pharmacy_id' => $this->pharmacy->id, 'client_id' => $b->id, 'topic' => 'Ordonnance', 'status' => 'open', 'unread_pharmacy' => 0,
            'last_message_at' => $this->now->setTime(9, 5)->min($this->now), 'created_at' => $this->now->setTime(9, 2)->min($this->now)]);
        $second->messages()->create(['from' => 'client', 'body' => 'Voici mon ordonnance, est-ce que vous avez tout ?', 'read_at' => $second->last_message_at, 'created_at' => $second->created_at, 'updated_at' => $second->created_at]);
        $second->messages()->create(['from' => 'pharmacy', 'pharmacy_user_id' => $this->team['assistante']->id, 'body' => 'Bien reçu. Passez avec l\'original.', 'created_at' => $second->last_message_at, 'updated_at' => $second->last_message_at]);
        $closed = Conversation::create(['pharmacy_id' => $this->pharmacy->id, 'client_id' => $this->clients[2]->id, 'topic' => 'Conseil', 'product' => 'Cystinol', 'status' => 'closed',
            'closed_at' => $this->now->subDays(2), 'closed_by' => $this->team['titulaire']?->id, 'last_message_at' => $this->now->subDays(2), 'created_at' => $this->now->subDays(2)->subHour()]);
        $closed->messages()->create(['from' => 'client', 'body' => 'Combien de sachets par jour ?', 'read_at' => $closed->created_at, 'created_at' => $closed->created_at, 'updated_at' => $closed->created_at]);
        $closed->messages()->create(['from' => 'pharmacy', 'pharmacy_user_id' => $this->team['titulaire']?->id, 'body' => 'Deux sachets par jour pendant 5 jours.', 'created_at' => $closed->last_message_at, 'updated_at' => $closed->last_message_at]);
    }

    private function articles(): void
    {
        $articles = [
            ['Paracétamol : ne dépassez pas 3 g par jour', 'conseil', 'Médicaments', 'titulaire', 1284, 41, 186, 10],
            ['Infection urinaire : les bons réflexes', 'astuce', 'Prévention', 'assistante', 642, 12, 74, 2],
        ];
        foreach ($articles as [$title, $type, $theme, $by, $views, $shares, $likes, $day]) {
            $at = CarbonImmutable::create($this->now->year, 11, $day, $by === 'titulaire' ? 11 : 15, $by === 'titulaire' ? 30 : 10)->min($this->now->subDay());
            $article = Article::updateOrCreate(['title' => $title], ['pharmacy_id' => $this->pharmacy->id, 'pharmacy_user_id' => $this->team[$by]?->id, 'author' => $this->team[$by]?->name,
                'type' => $type, 'theme' => $theme, 'status' => 'published', 'views' => $views, 'shares' => $shares, 'reports' => 0, 'published_at' => $at,
                'body' => "{$title}.\n\nConseil rédigé par l’équipe de la {$this->pharmacy->name}. Demandez toujours l’avis de votre pharmacien avant de modifier un traitement.",
                'created_at' => $at->subHours(2), 'updated_at' => $at]);
            DB::table('article_likes')->where('article_id', $article->id)->delete();
            DB::table('article_likes')->insert(array_map(fn (Client $client) => ['article_id' => $article->id, 'client_id' => $client->id, 'created_at' => $at->addDay()],
                Client::orderBy('id')->take(min($likes, Client::count()))->get()->all()));
        }
    }

    private function box(): void
    {
        $box = CollectionBox::updateOrCreate(['pharmacy_id' => $this->pharmacy->id], [
            'code' => 'BX-0102', 'qr_payload' => 'RAPIDPHARMA-BOX-BX-0102', 'capacity' => 40, 'fill' => 31, 'status' => 'active',
            'description' => 'À droite de l’entrée, contre le présentoir de parapharmacie. Box verte de 40 L avec trappe de dépôt sécurisée.',
            'installed_at' => $this->now->subDays(61), 'last_collected_at' => $this->now->subDays(38),
        ]);
        if (! $box->deposits()->exists()) {
            for ($n = 0; $n < 9; $n++) {
                $deposit = $box->deposits()->create(['client_id' => $this->clients[$n % count($this->clients)]->id, 'scanned_at' => $this->now->subDays(30 - $n * 3)]);
                $deposit->items()->create(['product' => 'Médicaments périmés', 'quantity' => '3 boîte(s)', 'state' => 'expired']);
            }
        }
    }

    /** Journal des sept derniers jours, avec le détail de chaque action. */
    private function journal(): void
    {
        $at = fn (int $days, string $time) => $this->now->subDays($days)->setTimeFromTimeString($time)->min($this->now->subMinutes(1));
        $lines = [
            ['titulaire', 'Code remis au comptoir', 'K7P 42Q', 'K7P 42Q · au comptoir', $at(0, '10:12')],
            ['assistante', 'Code envoyé par notification', 'D4X 19B', 'D4X 19B · à 07 •• •• 31', $at(0, '09:40')],
            ['titulaire', 'Mise de côté confirmée', 'RQ4 T18', 'RQ4 T18 · Cystinol × 1 · frais 100 FCFA', $at(0, '09:14')],
            ['assistante', 'Discussion répondue', '#2', 'Ordonnance · 05 •• •• 12', $at(0, '09:05')],
            ['assistante', 'Réponse envoyée', 'RQ-FLAM-0003', '« Tout disponible » · Requête H2C 09D · Cystinol × 1 · 6 200 FCFA · en 48 s', $at(0, '08:51')],
            ['assistante', 'Retrait validé', 'RB9 X07', 'RB9 X07 · encaissé 5 200 FCFA par Wave', $at(1, '09:40')],
            ['titulaire', 'Réponse envoyée', 'RQ-FLAM-0004', '« En partie » · Requête B9X 07K · Augmentin 1 g × 1 · 5 200 FCFA · équivalent Efferalgan 500 mg · en 1 min 11', $at(1, '08:20')],
            ['assistant', 'Réponse envoyée', 'RQ-FLAM-0005', '« Indisponible » · Requête P2W 66N · en 1 min 58', $at(1, '16:02')],
            ['titulaire', 'Prise en charge ajoutée', 'MCI', 'Ajout de MCI', $at(11, '18:20')],
            ['titulaire', 'Conseil soumis', 'Paracétamol : ne dépassez pas 3 g par jour', 'Paracétamol : ne dépassez pas 3 g par jour', $at(5, '11:30')],
            ['assistante', 'Conseil soumis', 'Infection urinaire : les bons réflexes', 'Infection urinaire : les bons réflexes', $at(3, '15:10')],
            ['titulaire', 'Droits modifiés', $this->team['assistant']?->name, 'retrait de Mises de côté', $at(6, '08:45')],
        ];
        foreach ($lines as [$by, $action, $target, $details, $when]) {
            if (! $this->team[$by]) {
                continue;
            }
            PharmacyActivity::create(['pharmacy_id' => $this->pharmacy->id, 'pharmacy_user_id' => $this->team[$by]->id, 'action' => $action, 'category' => PharmacyActivity::categoryOf($action),
                'target' => $target, 'details' => $details, 'device' => 'web', 'created_at' => $when]);
        }
        // Les jours précédents : quelques codes et réponses pour remplir le graphique et le tableau par membre.
        foreach (range(1, 6) as $day) {
            foreach (['titulaire', 'assistante', 'assistant'] as $k => $by) {
                for ($n = 0; $n < 2 - intdiv($k, 2); $n++) {
                    $when = $this->now->subDays($day)->setTime(9 + $k * 2 + $n, 10 * $n + 5);
                    $client = $this->clients[($day + $k + $n) % count($this->clients)];
                    $search = $this->search(sprintf('RQ-FLAM-%02d%02d', $day, $k * 2 + $n + 10), sprintf('Z%dQ %d%sK', $day, $k, chr(65 + $n + $k * 2)), 'liste', [['n' => 'Paracétamol 1 g', 'q' => '1 boîte']], null, 1.1, $when, 'answered', $client, $by);
                    $this->answer($search, 'all', [['n' => 'Paracétamol 1 g', 'q' => 1, 'available' => true, 'unit_price' => 1200, 'equivalent' => null]], [72, 51, 118][$k] + $n * 6, $by);
                }
            }
        }
    }
}
