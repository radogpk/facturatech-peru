<?php

namespace App\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

class CpeStorage
{
    public static function diskName(): string
    {
        return (string) config('filesystems.cpe_disk', config('filesystems.default', 'local'));
    }

    public static function disk(): Filesystem
    {
        return Storage::disk(self::diskName());
    }
}
