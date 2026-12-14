<?php

namespace Beebmx\KirbyStorage\Cms;

use Beebmx\KirbyStorage\Content\Index;
use Beebmx\KirbyStorage\Path;
use Closure;
use Kirby\Cms\App;
use Kirby\Cms\File as KirbyFile;
use Kirby\Cms\Files;
use Kirby\Cms\Media;
use Kirby\Cms\Page;
use Kirby\Cms\Site;
use Kirby\Cms\User;
use Kirby\Exception\Exception;
use Kirby\Filesystem\F;
use Kirby\Filesystem\File as Asset;
use Kirby\Filesystem\Mime;
use Kirby\Image\Image;
use Kirby\Toolkit\Str;
use Throwable;

class File extends KirbyFile
{
    public static function swapFiles(Page|Site|User $model, bool $children = true): void
    {
        $files = Closure::bind(fn () => $this->files, $model, $model::class)();

        if ($files instanceof Files) {
            foreach ($files as $id => $file) {
                if ($file instanceof self === false) {
                    $files->set($id, static::fromFile($file));
                }
            }
        }

        if ($children === false || $model instanceof User) {
            return;
        }

        foreach ([$model->children, $model->drafts] as $pages) {
            foreach ($pages ?? [] as $page) {
                static::swapFiles($page);
            }
        }
    }

    public static function fromFile(KirbyFile $file): static
    {
        return new static($file->propertyData);
    }

    /**
     * @return array{size: int, modified: int}|null
     */
    protected function diskEntry(): ?array
    {
        try {
            return $this->diskIndex()?->file($this->diskPath());
        } catch (Throwable) {
            return null;
        }
    }

    public function exists(): bool
    {
        return $this->diskEntry() !== null || parent::exists();
    }

    public function size(): int
    {
        return $this->diskEntry()['size'] ?? F::size($this->root());
    }

    public function niceSize(string|false|null $locale = null): string
    {
        return F::niceSize($this->size(), $locale);
    }

    public function mime(): ?string
    {
        if (is_file($this->root())) {
            return F::mime($this->root());
        }

        return Mime::fromExtension(F::extension($this->filename()));
    }

    public function isResizable(): bool
    {
        return in_array(F::extension($this->filename()), Image::$resizableTypes, true);
    }

    public function isViewable(): bool
    {
        return in_array(F::extension($this->filename()), Image::$viewableTypes, true);
    }

    public function asset(array|string|null $props = null): Asset
    {
        if ($this->asset !== null) {
            return $this->asset;
        }

        if (is_file($this->root())) {
            return parent::asset($props);
        }

        return $this->asset = $this->assetFactory(['root' => $this->mediaCopy()]);
    }

    public function publish(): static
    {
        if (is_file($this->root())) {
            return parent::publish();
        }

        $this->guards()->validators()->validateFile(mime: false);

        $version = dirname($this->mediaRoot());
        Media::unpublish(dirname($version), $this, $version);

        $this->mediaCopy();

        return $this;
    }

    public function mediaCopy(): string
    {
        $local = $this->mediaRoot();

        if (is_file($local) === false) {
            static::copyFromDisk($this->root(), $local, $this->kirby());
        }

        return $local;
    }

    public static function copyFromDisk(string $root, string $target, ?App $kirby = null): bool
    {
        $kirby ??= App::instance();

        foreach (['content', 'accounts'] as $name) {
            try {
                $index = Index::of($name, $kirby);
                $path = $index?->pathOf($root);
            } catch (Throwable) {
                continue;
            }

            if ($index === null || $path === null || $index->file($path) === null) {
                continue;
            }

            if (($stream = $index->disk()->readStream($path)) === null) {
                return false;
            }

            $temporary = dirname($target).'/.'.basename($target).'.'.Str::random(8);
            F::write($temporary, '');

            try {
                if (($local = fopen($temporary, 'wb')) === false || stream_copy_to_stream($stream, $local) === false) {
                    throw new Exception(message: 'Could not download the file "'.$path.'" from the disk');
                }

                fclose($local);

                return rename($temporary, $target);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }

                F::remove($temporary);
            }
        }

        return false;
    }

    public function diskPath(): string
    {
        return Path::file($this);
    }

    protected function modifiedFile(): int
    {
        return $this->diskEntry()['modified'] ?? parent::modifiedFile();
    }

    protected function diskIndex(): ?Index
    {
        return Index::of(Path::rootOf($this), $this->kirby());
    }
}
