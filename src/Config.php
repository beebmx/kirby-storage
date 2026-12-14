<?php

namespace Beebmx\KirbyStorage;

use Beebmx\KirbyStorage\Facades\Storage;
use Kirby\Cms\App;
use League\Flysystem\Visibility;

class Config
{
    public static function prefix(?App $kirby = null): string
    {
        $prefix = static::kirby($kirby)->option('beebmx.storage.prefix', '/');

        return is_string($prefix) ? Path::join($prefix) : '';
    }

    /**
     * @return array<int, string>
     */
    public static function privateRoots(?App $kirby = null): array
    {
        $option = static::option('private', $kirby);
        $roots = array_key_exists('roots', $option) ? $option['roots'] : ['accounts', 'license', 'sessions'];
        $roots = is_array($roots) ? $roots : [$roots];

        return array_values(array_unique(array_filter($roots, fn ($root) => is_string($root) && $root !== '' && $root !== 'content')));
    }

    public static function sync(string $key, ?App $kirby = null): ?string
    {
        $disk = static::option('sync', $kirby)[$key] ?? null;

        return is_string($disk) && $disk !== '' ? $disk : null;
    }

    public static function contentVisibility(?App $kirby = null): string
    {
        $visibility = static::option('content', $kirby)['visibility'] ?? Visibility::PUBLIC;

        return $visibility === Visibility::PRIVATE ? Visibility::PRIVATE : Visibility::PUBLIC;
    }

    public static function visibility(string $root, string $path = '', ?App $kirby = null): string
    {
        $kirby = static::kirby($kirby);

        if ($root !== 'content' || Path::isUnpublished($path) || str_ends_with($path, '.'.$kirby->contentExtension())) {
            return Visibility::PRIVATE;
        }

        return static::contentVisibility($kirby);
    }

    public static function contentDisk(?App $kirby = null): Filesystem
    {
        return static::disk('content', $kirby);
    }

    public static function privateDisk(?App $kirby = null): Filesystem
    {
        return static::disk('private', $kirby);
    }

    public static function diskOf(string $root, ?App $kirby = null): ?Filesystem
    {
        return match (true) {
            $root === 'content' => static::contentDisk($kirby),
            in_array($root, static::privateRoots($kirby), true) => static::privateDisk($kirby),
            default => null,
        };
    }

    public static function storageOf(string $root, ?App $kirby = null): ?Filesystem
    {
        $kirby = static::kirby($kirby);
        $disk = static::diskOf($root, $kirby);

        if ($disk === null || Storage::manager($kirby)->isKirbyRoot($disk, $root)) {
            return null;
        }

        return $disk;
    }

    /**
     * @return array<string, Filesystem>
     */
    public static function stored(?App $kirby = null): array
    {
        $kirby = static::kirby($kirby);
        $stored = [];

        foreach (['content', ...static::privateRoots($kirby)] as $root) {
            if (($disk = static::storageOf($root, $kirby)) !== null) {
                $stored[$root] = $disk;
            }
        }

        return $stored;
    }

    protected static function disk(string $type, ?App $kirby): Filesystem
    {
        $kirby = static::kirby($kirby);
        $manager = Storage::manager($kirby);
        $disk = static::option($type, $kirby)['disk'] ?? null;

        if ($disk === false) {
            return $manager->kirbyDisk();
        }

        return $manager->disk(is_string($disk) && $disk !== '' ? $disk : null);
    }

    /**
     * @return array<string, mixed>
     */
    protected static function option(string $type, ?App $kirby): array
    {
        $option = static::kirby($kirby)->option('beebmx.storage.'.$type);

        return match (true) {
            is_array($option) => $option,
            $option === null => [],
            default => ['disk' => $option],
        };
    }

    protected static function kirby(?App $kirby): App
    {
        return $kirby ?? App::instance();
    }
}
