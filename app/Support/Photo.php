<?php

namespace App\Support;

use App\Exceptions\ApiException;
use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/** Photos envoyées par les patients, toujours réencodées en JPEG : la position GPS qu'elles contiennent est retirée. */
class Photo
{
    public const RULES = ['file', 'mimes:jpg,png,webp', 'max:5120', 'dimensions:min_width=64,min_height=64,max_width=4100,max_height=4100'];

    public static function open(UploadedFile $file): GdImage
    {
        return @imagecreatefromstring($file->get()) ?: throw new ApiException(422, 'image_unreadable', "Cette image n'a pas pu être lue. Choisissez-en une autre.");
    }

    /** Copie une zone de l'image, à la taille voulue, sur fond blanc. */
    public static function resize(GdImage $source, int $x, int $y, int $width, int $height, int $toWidth, int $toHeight): GdImage
    {
        $image = imagecreatetruecolor($toWidth, $toHeight);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imagecopyresampled($image, $source, 0, 0, $x, $y, $toWidth, $toHeight, $width, $height);

        return $image;
    }

    /** Enregistre l'image remise à l'endroit et renvoie son chemin. $original porte l'orientation de la prise de vue. */
    public static function save(GdImage $image, UploadedFile $original, string $folder): string
    {
        // Les téléphones enregistrent souvent la photo couchée, avec son orientation à part.
        $exif = $original->getMimeType() === 'image/jpeg' ? @exif_read_data($original->getRealPath()) : [];
        $angle = [3 => 180, 6 => 270, 8 => 90][$exif['Orientation'] ?? 1] ?? 0;
        if ($angle) {
            $image = imagerotate($image, $angle, 0);
        }

        ob_start();
        imagejpeg($image, null, 85);
        $path = $folder.'/'.Str::random(40).'.jpg';
        Storage::put($path, ob_get_clean()) ?: throw new RuntimeException('Photo non enregistrée.');

        return $path;
    }

    /** Photo entière, réduite si elle dépasse $max pixels de côté. */
    public static function store(UploadedFile $file, string $folder, int $max = 2000): string
    {
        $source = self::open($file);
        [$width, $height] = [imagesx($source), imagesy($source)];
        $ratio = min(1, $max / max($width, $height));

        return self::save(self::resize($source, 0, 0, $width, $height, max(1, (int) round($width * $ratio)), max(1, (int) round($height * $ratio))), $file, $folder);
    }
}
