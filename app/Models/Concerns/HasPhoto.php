<?php

namespace App\Models\Concerns;

use App\Support\Photo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/** Photo d'un produit de l'espace santé (photo_path) ; le fichier disparaît avec l'élément. */
trait HasPhoto
{
    protected static function bootHasPhoto(): void
    {
        static::deleted(fn (self $model) => $model->photo_path && Storage::delete($model->photo_path));
    }

    public function replacePhoto(?UploadedFile $file): void
    {
        $old = $this->photo_path;
        $this->update(['photo_path' => $file ? Photo::store($file, 'health', 1200) : null]);
        if ($old) {
            Storage::delete($old);
        }
    }

    /** Adresse signée, stable pendant une heure pour profiter du cache de l'application. */
    public function photoUrl(): ?string
    {
        return $this->photo_path ? Storage::temporaryUrl($this->photo_path, now()->startOfHour()->addHours(2)) : null;
    }
}
