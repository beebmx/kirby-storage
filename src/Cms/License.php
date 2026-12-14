<?php

namespace Beebmx\KirbyStorage\Cms;

use Beebmx\KirbyStorage\Config;
use Beebmx\KirbyStorage\Filesystem;
use Beebmx\KirbyStorage\Path;
use Kirby\Cms\App;
use Kirby\Cms\License as KirbyLicense;
use Kirby\Data\Json;
use Kirby\Filesystem\F;
use League\Flysystem\Visibility;
use Throwable;

class License extends KirbyLicense
{
    public static function read(): static
    {
        if (($disk = static::disk()) === null) {
            return parent::read();
        }

        try {
            $license = Json::decode($disk->get(static::path()) ?? '');
        } catch (Throwable) {
            return new static;
        }

        return new static(
            ...static::polyfill($license),
            failures: (int) ($license['failures'] ?? 0),
            checked: $license['checked'] ?? null
        );
    }

    public function delete(): bool
    {
        $deleted = parent::delete();

        if (($disk = static::disk()) === null) {
            return $deleted;
        }

        return $disk->delete(static::path());
    }

    public function reissue(): void
    {
        parent::reissue();

        static::store();
    }

    public function save(): bool
    {
        return parent::save() && static::store();
    }

    protected static function store(): bool
    {
        $root = static::root();

        if (($disk = static::disk()) === null || is_file($root) === false) {
            return true;
        }

        if ($disk->put(static::path(), F::read($root), ['visibility' => Visibility::PRIVATE]) !== true) {
            return false;
        }

        return F::remove($root);
    }

    protected static function disk(): ?Filesystem
    {
        return Config::storageOf('license', App::instance());
    }

    protected static function path(): string
    {
        return Path::root('license', App::instance());
    }
}
