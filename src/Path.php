<?php

namespace Beebmx\KirbyStorage;

use Kirby\Cms\App;
use Kirby\Cms\File;
use Kirby\Cms\ModelWithContent;
use Kirby\Cms\User;
use Kirby\Exception\LogicException;

class Path
{
    public static function base(?App $kirby = null): string
    {
        $kirby ??= App::instance();

        return static::normalize($kirby->root('base') ?? $kirby->root('index'));
    }

    public static function root(string $name, ?App $kirby = null): string
    {
        $kirby ??= App::instance();
        $root = static::kirbyRoot($name, $kirby);
        $base = static::base($kirby);

        $relative = str_starts_with($root.'/', $base.'/')
            ? substr($root, strlen($base))
            : basename($root);

        return static::join(Config::prefix($kirby), $relative);
    }

    public static function of(string $path, string $root, ?App $kirby = null): string
    {
        $kirby ??= App::instance();
        $path = static::normalize($path);
        $local = static::kirbyRoot($root, $kirby);

        if ($path === $local) {
            return static::root($root, $kirby);
        }

        if (str_starts_with($path, $local.'/') === false) {
            throw new LogicException('The path "'.$path.'" is not in the "'.$root.'" root of Kirby');
        }

        return static::join(static::root($root, $kirby), substr($path, strlen($local)));
    }

    public static function rootOf(ModelWithContent $model): string
    {
        $model = $model instanceof File ? $model->parent() : $model;

        return $model instanceof User ? 'accounts' : 'content';
    }

    public static function model(ModelWithContent $model): string
    {
        $root = $model instanceof File ? dirname($model->root()) : $model->root();

        return static::of($root, static::rootOf($model), $model->kirby());
    }

    public static function file(File $file): string
    {
        return static::of($file->root(), static::rootOf($file), $file->kirby());
    }

    public static function isUnpublished(string $path): bool
    {
        $segments = explode('/', static::join($path));

        return in_array('_drafts', $segments, true) || in_array('_changes', $segments, true);
    }

    public static function join(string ...$parts): string
    {
        $parts = array_map(fn (string $part) => trim(str_replace('\\', '/', $part), '/'), $parts);

        return implode('/', array_filter($parts, fn (string $part) => $part !== ''));
    }

    public static function normalize(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $absolute = str_starts_with($path, '/');
        $segments = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..' && $segments !== [] && end($segments) !== '..') {
                array_pop($segments);

                continue;
            }

            $segments[] = $segment;
        }

        return ($absolute ? '/' : '').implode('/', $segments);
    }

    protected static function kirbyRoot(string $name, App $kirby): string
    {
        $root = $kirby->root($name);

        if (is_string($root) === false || $root === '') {
            throw new LogicException('The root "'.$name.'" of Kirby is not set');
        }

        return static::normalize($root);
    }
}
