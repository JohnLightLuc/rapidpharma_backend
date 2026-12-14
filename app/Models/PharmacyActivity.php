<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PharmacyActivity extends Model
{
    protected $table = 'pharmacy_activity';

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    /** Filtres du journal, dans l'ordre de l'écran Activité. */
    public const FILTERS = [
        'codes' => 'Codes',
        'reponses' => 'Réponses',
        'retraits' => 'Mises de côté',
        'discussions' => 'Discussions',
        'articles' => 'Articles',
        'agrements' => 'Agréments',
        'equipe' => 'Équipe',
    ];

    /** Catégorie de chaque action ; les autres (connexion, profil, box…) vont dans « officine ». */
    public const CATEGORIES = [
        'Code remis au comptoir' => 'codes',
        'Code envoyé par notification' => 'codes',
        'Réponse envoyée' => 'reponses',
        'Requête ignorée' => 'reponses',
        'Mise de côté confirmée' => 'retraits',
        'Mise de côté refusée' => 'retraits',
        'Retrait validé' => 'retraits',
        'Discussion répondue' => 'discussions',
        'Discussion clôturée' => 'discussions',
        'Discussion rouverte' => 'discussions',
        'Conseil soumis' => 'articles',
        'Conseil dépublié' => 'articles',
        'Conseil supprimé' => 'articles',
        'Prise en charge ajoutée' => 'agrements',
        'Prise en charge retirée' => 'agrements',
        'Prises en charge confirmées' => 'agrements',
        'Membre ajouté' => 'equipe',
        'Membre modifié' => 'equipe',
        'Droits modifiés' => 'equipe',
        'Membre réactivé' => 'equipe',
        'Membre désactivé' => 'equipe',
        'Membre retiré' => 'equipe',
    ];

    public static function categoryOf(string $action): string
    {
        return self::CATEGORIES[$action] ?? 'officine';
    }

    public function pharmacy(): BelongsTo
    {
        return $this->belongsTo(Pharmacy::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(PharmacyUser::class, 'pharmacy_user_id')->withTrashed();
    }
}
