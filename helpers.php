<?php

use Beebmx\KirbyStorage\Facades\Storage;
use Beebmx\KirbyStorage\Filesystem;
use Beebmx\KirbyStorage\StorageManager;

if (! function_exists('storage')) {
    /**
     * Returns a disk by its name, or the manager of the disks without a name
     */
    function storage(?string $disk = null): Filesystem|StorageManager
    {
        return $disk === null
            ? Storage::manager()
            : Storage::disk($disk);
    }
}
