<?php

namespace App\Models\Concerns;

use App\Support\Photo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/** Photo facultative (photo_path) ; le fichier disparaît avec l'élément. */
trait HasPhoto
{
    protected static function bootHasPhoto(): void
    {
        static::deleted(fn (self $model) => $model->photo_path && Storage::delete($model->photo_path));
    }

    public function replacePhoto(?UploadedFile $file, string $folder = 'health'): void
    {
        $old = $this->photo_path;
        $this->update(['photo_path' => $file ? Photo::store($file, $folder, 1200) : null]);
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
