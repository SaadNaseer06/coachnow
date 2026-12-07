<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Player photo on the dashboard. Parents take a picture or pick one from their phone.
 * Every upload is redrawn as a small square JPEG, which also drops the phone's
 * location data, and only the account owner can open it.
 */
class AccountPhotoController extends Controller
{
    private const SIZE = 480;

    private const MAX_PIXELS = 50_000_000;

    public function show(Request $request): BinaryFileResponse
    {
        $path = (string) $request->user()->photo_path;
        $disk = Storage::disk('local');

        abort_if($path === '' || ! $disk->exists($path), 404);

        // Not public: only this browser may keep a copy, never a shared cache.
        $response = new BinaryFileResponse($disk->path($path), 200, [
            'Content-Type' => 'image/jpeg',
            'X-Content-Type-Options' => 'nosniff',
        ], false);
        $response->setPrivate();
        $response->setMaxAge(2592000);

        return $response;
    }

    public function update(Request $request): JsonResponse|RedirectResponse
    {
        $request->validate([
            'photo' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:12288'],
        ], [
            'photo.required' => 'Choose a photo to upload.',
            'photo.uploaded' => 'That photo didn’t upload. Please try again.',
            'photo.image' => 'That file isn’t a photo. Try a JPG or PNG.',
            'photo.mimes' => 'That file isn’t a photo. Try a JPG or PNG.',
            'photo.max' => 'That photo is too large. Try one under 12 MB.',
        ]);

        $jpeg = $this->squareJpeg((string) $request->file('photo')->getRealPath());
        if ($jpeg === null) {
            throw ValidationException::withMessages(['photo' => 'That photo couldn’t be read. Try a JPG or PNG.']);
        }

        $user = $request->user();
        $path = 'player-photos/'.$user->id.'-'.Str::random(24).'.jpg';
        Storage::disk('local')->put($path, $jpeg);

        $user->deleteStoredPhoto();
        $user->forceFill(['photo_path' => $path])->save();

        if ($request->expectsJson()) {
            return response()->json(['url' => $user->photoUrl(), 'message' => 'Photo saved.']);
        }

        return redirect()->route('player-dashboard')->with('success', 'Photo saved.');
    }

    public function destroy(Request $request): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        $user->deleteStoredPhoto();
        $user->forceFill(['photo_path' => null])->save();

        if ($request->expectsJson()) {
            return response()->json(['url' => null, 'message' => 'Photo removed.']);
        }

        return redirect()->route('player-dashboard')->with('success', 'Photo removed.');
    }

    /** Centre-crop to a square, turn it the right way up and save as JPEG (no metadata kept). */
    private function squareJpeg(string $file): ?string
    {
        $info = @getimagesize($file);
        if (! $info || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > self::MAX_PIXELS) {
            return null;
        }

        $this->raiseMemoryLimit();

        $source = @imagecreatefromstring((string) file_get_contents($file));
        if ($source === false) {
            return null;
        }

        if (($info[2] ?? null) === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $orientation = (int) (@exif_read_data($file)['Orientation'] ?? 1);
            $turned = match ($orientation) {
                3 => imagerotate($source, 180, 0),
                6 => imagerotate($source, -90, 0),
                8 => imagerotate($source, 90, 0),
                default => $source,
            };
            if ($turned !== false && $turned !== $source) {
                imagedestroy($source);
                $source = $turned;
            }
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $side = min($width, $height);
        $size = min(self::SIZE, $side);

        $square = imagecreatetruecolor($size, $size);
        imagefill($square, 0, 0, imagecolorallocate($square, 255, 255, 255));
        imagecopyresampled(
            $square, $source, 0, 0,
            intdiv($width - $side, 2), intdiv($height - $side, 2),
            $size, $size, $side, $side
        );
        imagedestroy($source);

        ob_start();
        imagejpeg($square, null, 85);
        $jpeg = (string) ob_get_clean();
        imagedestroy($square);

        return $jpeg !== '' ? $jpeg : null;
    }

    /** Big phone photos need room to decode. */
    private function raiseMemoryLimit(): void
    {
        $limit = (string) ini_get('memory_limit');
        if ($limit === '-1') {
            return;
        }

        $bytes = (int) $limit;
        $unit = strtolower(substr($limit, -1));
        $bytes *= match ($unit) {
            'g' => 1024 ** 3,
            'm' => 1024 ** 2,
            'k' => 1024,
            default => 1,
        };

        if ($bytes < 384 * 1024 ** 2) {
            @ini_set('memory_limit', '384M');
        }
    }
}
