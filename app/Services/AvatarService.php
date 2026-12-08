<?php

namespace App\Services;

use App\Models\Client;
use App\Support\Photo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class AvatarService
{
    private const SIZE = 512;

    /** Photo recadrée en carré. */
    public function store(Client $client, UploadedFile $file): void
    {
        $source = Photo::open($file);
        $side = min(imagesx($source), imagesy($source));
        $image = Photo::resize($source, intdiv(imagesx($source) - $side, 2), intdiv(imagesy($source) - $side, 2), $side, $side, self::SIZE, self::SIZE);

        $this->replace($client, Photo::save($image, $file, 'avatars'));
    }

    public function remove(Client $client): void
    {
        $this->replace($client, null);
    }

    private function replace(Client $client, ?string $path): void
    {
        $old = $client->avatar_path;
        $client->update(['avatar_path' => $path]);
        if ($old) {
            Storage::delete($old);
        }
    }
}
