<?php

namespace App\Models;

use App\Exceptions\ApiException;
use App\Services\AdminNotifier;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Organisme extends Model
{
    /** Statuts visibles dans la liste commune : un organisme ajouté l'est avant même sa validation (RG-71). */
    public const LISTED = ['ok', 'new', 'dup'];

    protected $guarded = ['id'];

    /** Réutilise l'organisme de même nom, ou celui avec lequel il a été fusionné, sinon l'ajoute (RG-71 à RG-74). */
    public static function findOrDeclare(string $name, string $type, Model $by): self
    {
        $organisme = static::firstOrCreate(['name' => static::normalizeName($name)], [
            'type' => $type,
            'status' => 'new',
            'declared_by_type' => $by->getMorphClass(),
            'declared_by_id' => $by->getKey(),
        ]);

        if ($organisme->wasRecentlyCreated) {
            AdminNotifier::notify('orgs', "Organisme déclaré · {$organisme->name}", 'À valider avant qu’il soit proposé à tous', ['screen' => 'organismes', 'ref' => (string) $organisme->id]);
        }
        while ($organisme->status === 'merged' && $organisme->mergedInto) {
            $organisme = $organisme->mergedInto;
        }
        if (! in_array($organisme->status, self::LISTED, true)) {
            throw new ApiException(422, 'organisme_unavailable', "Cet organisme n'est pas pris en charge par RapidPharma.");
        }

        return $organisme;
    }

    public static function normalizeName(string $name): string
    {
        return mb_strtoupper(preg_replace('/\s+/u', ' ', trim($name)));
    }

    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(self::class, 'merged_into');
    }

    public function clients(): BelongsToMany
    {
        return $this->belongsToMany(Client::class);
    }

    public function pharmacies(): BelongsToMany
    {
        return $this->belongsToMany(Pharmacy::class)->withTimestamps();
    }

    /** Nom toujours en MAJUSCULES, espaces normalisés (RG-72). */
    protected function name(): Attribute
    {
        return Attribute::set(fn (string $value) => static::normalizeName($value));
    }
}
