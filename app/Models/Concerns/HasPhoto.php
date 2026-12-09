<?php

namespace App\Models\Concerns;

use App\Support\Photo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/** Photo facultative (photo_path, ou la colonne PHOTO du modèle) ; le fichier disparaît avec l'élément. */
trait HasPhoto
{
    protected static function bootHasPhoto(): void
    {
        static::deleted(fn (self $model) => $model->{self::photoColumn()} && Storage::delete($model->{self::photoColumn()}));
    }

    public function replacePhoto(?UploadedFile $file, string $folder = 'health'): void
    {
        $old = $this->{self::photoColumn()};
        $this->update([self::photoColumn() => $file ? Photo::store($file, $folder, 1200) : null]);
        if ($old) {
            Storage::delete($old);
        }
    }

    /** Adresse signée, stable pendant une heure pour profiter du cache de l'application. */
    public function photoUrl(): ?string
    {
        $path = $this->{self::photoColumn()};

        return $path ? Storage::temporaryUrl($path, now()->startOfHour()->addHours(2)) : null;
    }

    private static function photoColumn(): string
    {
        return defined(static::class.'::PHOTO') ? static::PHOTO : 'photo_path';
    }
}
