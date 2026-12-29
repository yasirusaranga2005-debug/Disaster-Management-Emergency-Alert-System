<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class ProfilePhoto
{
    private static function path(User $user): string
    {
        $identity=$user->getKey().'|'.$user->getRawOriginal('created_at');
        return 'dmeas-avatars/'.hash_hmac('sha256',$identity,(string)config('app.key')).'.jpg';
    }

    public static function exists(User $user): bool
    {
        try { return Storage::disk('local')->exists(self::path($user)); }
        catch (\Throwable) { return false; }
    }

    public static function read(User $user): ?string
    {
        return Storage::disk('local')->get(self::path($user));
    }

    public static function remove(User $user): bool
    {
        return Storage::disk('local')->delete(self::path($user));
    }

    public static function save(User $user,string $clean): bool
    {
        return Storage::disk('local')->put(self::path($user),$clean,'private');
    }

    public static function supported(): bool
    {
        return function_exists('imagecreatefromstring') && function_exists('imagejpeg')
            && function_exists('imagecreatetruecolor') && function_exists('imagecopyresampled');
    }

    public static function prepare(UploadedFile $file): string
    {
        $error=static fn($message)=>throw ValidationException::withMessages(['photo'=>$message]);
        if (!self::supported()) $error('Photo uploads require the PHP GD extension.');
        if (!$file->isValid() || !$file->getSize() || $file->getSize()>2097152) $error('Choose a file up to 2 MB.');
        $bytes=file_get_contents($file->getRealPath());
        $dim=$bytes ? @getimagesizefromstring($bytes) : false;
        $types=[IMAGETYPE_JPEG=>['jpg','jpeg'], IMAGETYPE_PNG=>['png']];
        if (!$dim || !isset($types[$dim[2]]) || !in_array(strtolower($file->getClientOriginalExtension()),$types[$dim[2]],true)) {
            $error('Choose a JPG or PNG image.');
        }
        [$w,$h]=$dim;
        if (min($w,$h)<32 || max($w,$h)>4096 || $w*$h>10000000) $error('Use an image 32–4096 pixels per side, up to 10 megapixels.');
        $source=@imagecreatefromstring($bytes);
        if (!$source) $error('The image could not be decoded.');
        if ($dim[2]===IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $exif=@exif_read_data($file->getRealPath(),'IFD0');
            $orientation=(int)($exif['Orientation']??1);
            if (in_array($orientation,[2,4,5,7],true)) imageflip($source,IMG_FLIP_HORIZONTAL);
            $degrees=match($orientation) {3,4=>180,5,8=>90,6,7=>-90,default=>0};
            if ($degrees) $source=imagerotate($source,$degrees,0);
        }
        $w=imagesx($source); $h=imagesy($source); $side=min($w,$h);
        $out=imagecreatetruecolor(320,320);
        imagefill($out,0,0,imagecolorallocate($out,255,255,255));
        imagecopyresampled($out,$source,0,0,intdiv($w-$side,2),intdiv($h-$side,2),320,320,$side,$side);
        ob_start();
        try {
            $ok=imagejpeg($out,null,88);
            $image=ob_get_contents();
        } finally { ob_end_clean(); }
        if (!$ok || !$image) $error('Could not process this photo.');
        return $image;
    }
}
