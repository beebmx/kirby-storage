<?php

use Beebmx\KirbyStorage\Cms\File as DiskFile;
use Beebmx\KirbyStorage\Config;
use Beebmx\KirbyStorage\Content\FilesystemStorage;
use Beebmx\KirbyStorage\Path;
use Beebmx\KirbyStorage\Session\FilesystemStore;
use Kirby\Cms\App;
use Kirby\Cms\File;
use Kirby\Cms\ModelWithContent;
use Kirby\Content\PlainTextStorage;
use Kirby\Content\Storage as ContentStorage;
use Kirby\Session\Store;
use League\Flysystem\Visibility;

return [
    'storage' => function (App $kirby, ModelWithContent $model): ContentStorage {
        $disk = Config::storageOf(Path::rootOf($model), $kirby);

        if ($disk === null) {
            return new PlainTextStorage(model: $model);
        }

        return new FilesystemStorage(model: $model, disk: $disk);
    },

    'file::url' => function (App $kirby, File $file): string {
        $root = Path::rootOf($file);
        $disk = Config::storageOf($root, $kirby);

        if ($disk === null || $disk->hasUrl() === false) {
            return $file->mediaUrl();
        }

        $path = Path::file($file);

        if (Config::visibility($root, $path, $kirby) !== Visibility::PUBLIC) {
            return $file->mediaUrl();
        }

        return $disk->url($path);
    },

    'session::store' => function (App $kirby): string|Store {
        if (($disk = Config::storageOf('sessions', $kirby)) === null) {
            return $kirby->nativeComponent('session::store')($kirby);
        }

        return new FilesystemStore(disk: $disk, path: Path::root('sessions', $kirby));
    },

    'thumb' => function (App $kirby, string $src, string $dst, array $options): string {
        $original = dirname($dst).'/'.basename($src);

        if (is_file($src) === false && (is_file($original) || DiskFile::copyFromDisk($src, $original, $kirby))) {
            $src = $original;
        }

        return $kirby->nativeComponent('thumb')($kirby, $src, $dst, $options);
    },
];
