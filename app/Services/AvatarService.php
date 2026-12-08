<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Client;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AvatarService
{
    private const SIZE = 512;

    /** Recadre en carré et réencode en JPEG, ce qui retire aussi la position GPS contenue dans les photos. */
    public function store(Client $client, UploadedFile $file): void
    {
        $source = @imagecreatefromstring($file->get());
        if (! $source) {
            throw new ApiException(422, 'image_unreadable', "Cette image n'a pas pu être lue. Choisissez-en une autre.");
        }

        $side = min(imagesx($source), imagesy($source));
        $image = imagecreatetruecolor(self::SIZE, self::SIZE);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imagecopyresampled($image, $source, 0, 0, intdiv(imagesx($source) - $side, 2), intdiv(imagesy($source) - $side, 2), self::SIZE, self::SIZE, $side, $side);

        // Les téléphones enregistrent souvent la photo couchée, avec son orientation à part.
        $exif = $file->getMimeType() === 'image/jpeg' ? @exif_read_data($file->getRealPath()) : [];
        $angle = [3 => 180, 6 => 270, 8 => 90][$exif['Orientation'] ?? 1] ?? 0;
        if ($angle) {
            $image = imagerotate($image, $angle, 0);
        }

        ob_start();
        imagejpeg($image, null, 85);
        $path = 'avatars/'.Str::random(40).'.jpg';
        Storage::put($path, ob_get_clean()) ?: throw new \RuntimeException('Photo de profil non enregistrée.');

        $this->replace($client, $path);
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
