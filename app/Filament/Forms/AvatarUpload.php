<?php

namespace App\Filament\Forms;

use App\Support\AvatarImage;
use Filament\Forms\Components\BaseFileUpload;
use Filament\Forms\Components\FileUpload;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * The profile photo field of the admin panel (own profile, user create / edit), with the app's
 * rules (POST /api/user/avatar): JPEG, PNG or WebP judged by the content, at most 10 MB, and stored
 * re-encoded by AvatarImage under a name of our own. Filament's image() alone takes any image/*,
 * SVG included, and stores the bytes as sent: an SVG with a script, opened from /storage on the
 * panel's own address, would run there.
 */
class AvatarUpload
{
    public static function make(string $name = 'avatar_url'): FileUpload
    {
        return FileUpload::make($name)
            ->label(__('Avatar'))
            ->avatar()
            // after avatar(), which calls image() and so sets image/*: only these, judged by the
            // content (Laravel's mimetypes rule)
            ->acceptedFileTypes(AvatarImage::MIME_TYPES)
            ->maxSize(AvatarImage::MAX_KB)
            ->disk('public')
            ->directory('avatars')
            ->visibility('public')
            ->imageEditor()
            ->saveUploadedFileUsing(static function (BaseFileUpload $component, TemporaryUploadedFile $file): string {
                $image = AvatarImage::fromFile($file->getRealPath(), $component->getStatePath());
                $path = $component->getDirectory() . '/' . Str::random(40) . '.' . $image['extension'];
                Storage::disk($component->getDiskName())->put($path, $image['contents'], 'public');

                return $path;
            });
    }
}
