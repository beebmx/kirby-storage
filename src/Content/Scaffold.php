<?php

namespace Beebmx\KirbyStorage\Content;

use Beebmx\KirbyStorage\Path;
use Kirby\Cms\App;
use Kirby\Cms\Page;
use Kirby\Cms\Site;
use Kirby\Filesystem\Dir;
use Kirby\Filesystem\F;

class Scaffold
{
    /**
     * @var array<int, string>
     */
    protected static array $folders = [];

    public static function page(Page $page): void
    {
        static::folder($page->root());
    }

    public static function children(Page|Site $model): void
    {
        $kirby = $model->kirby();
        $language = $kirby->multilang() ? '.'.$kirby->defaultLanguage()->code() : '';

        foreach ($model->childrenAndDrafts() as $page) {
            static::folder($page->root());

            $file = $page->root().'/'.$page->intendedTemplate()->name().$language.'.'.$kirby->contentExtension();

            if (file_exists($file) === false) {
                F::write($file, '');
            }
        }
    }

    public static function clean(string ...$folders): void
    {
        $folders = array_unique([...static::$folders, ...$folders]);
        static::$folders = [];

        // the deepest folders first
        usort($folders, fn (string $a, string $b) => substr_count($b, '/') <=> substr_count($a, '/'));

        foreach ($folders as $folder) {
            if (is_dir($folder) && static::isEmpty($folder)) {
                Dir::remove($folder);
            }

            static::prune(dirname($folder));
        }
    }

    public static function remove(string $file, string $root, ?App $kirby = null): void
    {
        $kirby ??= App::instance();

        if (is_file($file) || is_link($file)) {
            F::remove($file);
        }

        static::prune(dirname($file), $kirby->root($root));
    }

    public static function removeFolder(string $folder, string $root, ?App $kirby = null): void
    {
        $kirby ??= App::instance();

        if (is_dir($folder)) {
            Dir::remove($folder);
        }

        static::prune(dirname($folder), $kirby->root($root));
    }

    protected static function folder(string $folder): void
    {
        if (is_dir($folder) === false) {
            Dir::make($folder);
            static::$folders[] = $folder;
        }
    }

    protected static function isEmpty(string $folder): bool
    {
        foreach (Dir::read($folder, [], true) as $item) {
            if (is_dir($item) ? static::isEmpty($item) === false : filesize($item) !== 0) {
                return false;
            }
        }

        return true;
    }

    protected static function prune(string $folder, ?string $root = null): void
    {
        $kirby = App::instance();
        $roots = array_filter(array_map(
            fn (string $name) => is_string($path = $kirby->root($name)) ? Path::normalize($path) : null,
            $root === null ? ['content', 'accounts'] : []
        ));
        $roots = $root === null ? $roots : [Path::normalize($root)];
        $folder = Path::normalize($folder);

        foreach ($roots as $limit) {
            if (str_starts_with($folder.'/', $limit.'/') === false) {
                continue;
            }

            while ($folder !== $limit && str_starts_with($folder, $limit.'/') && is_dir($folder) && Dir::isEmpty($folder)) {
                Dir::remove($folder);
                $folder = dirname($folder);
            }
        }
    }
}
