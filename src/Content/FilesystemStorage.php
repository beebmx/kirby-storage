<?php

namespace Beebmx\KirbyStorage\Content;

use Beebmx\KirbyStorage\Config;
use Beebmx\KirbyStorage\Facades\Storage;
use Beebmx\KirbyStorage\Filesystem;
use Beebmx\KirbyStorage\Path;
use Kirby\Cache\Cache;
use Kirby\Cms\File;
use Kirby\Cms\Language;
use Kirby\Cms\ModelWithContent;
use Kirby\Content\PlainTextStorage;
use Kirby\Content\Storage as KirbyStorage;
use Kirby\Content\VersionId;
use Kirby\Data\Data;
use Kirby\Exception\Exception;
use WeakMap;

class FilesystemStorage extends PlainTextStorage
{
    /**
     * @var WeakMap<Filesystem, array<string, array<string, string>|null>>|null
     */
    protected static ?WeakMap $memory = null;

    protected ?Filesystem $disk = null;

    public function __construct(ModelWithContent $model, ?Filesystem $disk = null)
    {
        parent::__construct($model);

        $this->disk = $disk;
    }

    public function disk(): Filesystem
    {
        if ($this->disk !== null) {
            return $this->disk;
        }

        $kirby = $this->model->kirby();

        return $this->disk = Config::diskOf($this->root(), $kirby) ?? Storage::manager($kirby)->disk();
    }

    public function diskPath(VersionId $versionId, Language $language): string
    {
        return Path::of($this->contentFile($versionId, $language), $this->root(), $this->model->kirby());
    }

    public function root(): string
    {
        return Path::rootOf($this->model);
    }

    public function delete(VersionId $versionId, Language $language): void
    {
        $path = $this->diskPath($versionId, $language);

        if ($this->disk()->fileExists($path) && $this->disk()->delete($path) === false) {
            throw new Exception(message: 'Could not delete the content file "'.$path.'" of the disk');
        }

        $this->forget($path);
        $this->index()?->forget($path);
    }

    public function exists(VersionId $versionId, Language $language): bool
    {
        if ($this->stored($this->diskPath($versionId, $language)) !== null) {
            return true;
        }

        if ($versionId->is('latest') === false || $language->isDefault() === false) {
            return false;
        }

        $model = $this->model instanceof File
            ? Path::file($this->model)
            : Path::model($this->model);

        return match (true) {
            $this->model instanceof File => $this->stored($model) !== null,
            default => $this->index()?->isDirectory($model) ?? $this->disk()->directoryExists($model),
        };
    }

    public function isSameStorageLocation(
        VersionId $fromVersionId,
        Language $fromLanguage,
        ?VersionId $toVersionId = null,
        ?Language $toLanguage = null,
        ?KirbyStorage $toStorage = null
    ): bool {
        $toVersionId ??= $fromVersionId;
        $toLanguage ??= $fromLanguage;
        $toStorage ??= $this;

        if ($toStorage instanceof self === false || $toStorage->disk() !== $this->disk()) {
            return false;
        }

        return $this->diskPath($fromVersionId, $fromLanguage) === $toStorage->diskPath($toVersionId, $toLanguage);
    }

    public function modified(VersionId $versionId, Language $language): ?int
    {
        return $this->stored($this->diskPath($versionId, $language))['modified'] ?? null;
    }

    /**
     * @return array<string, string>
     */
    public function read(VersionId $versionId, Language $language): array
    {
        return $this->fields($this->diskPath($versionId, $language)) ?? [];
    }

    public function touch(VersionId $versionId, Language $language): void
    {
        $path = $this->diskPath($versionId, $language);

        if (($fields = $this->fields($path)) === null) {
            throw new Exception(message: 'Could not touch the content file "'.$path.'" of the disk');
        }

        $this->store($path, $fields);
    }

    public static function flush(): void
    {
        static::$memory = null;
    }

    /**
     * @param  array<string, string|null>  $fields
     */
    protected function write(VersionId $versionId, Language $language, array $fields): void
    {
        $fields = array_filter($fields, fn ($field) => $field !== null);

        // files only have content when there are fields
        if ($this->model instanceof File && $fields === []) {
            $this->delete($versionId, $language);

            return;
        }

        $this->store($this->diskPath($versionId, $language), $fields);
    }

    /**
     * @return array{size: int, modified: int}|null
     */
    protected function stored(string $path): ?array
    {
        if (($index = $this->index()) !== null) {
            return $index->file($path);
        }

        if ($this->disk()->fileExists($path) === false) {
            return null;
        }

        return ['size' => $this->disk()->size($path), 'modified' => $this->disk()->lastModified($path)];
    }

    /**
     * @return array<string, string>|null
     */
    protected function fields(string $path): ?array
    {
        $memory = static::memory($this->disk());

        if (array_key_exists($path, $memory)) {
            return $memory[$path];
        }

        if ($this->stored($path) === null) {
            $this->remember($path, null);

            return null;
        }

        $key = $this->cacheKey($path);
        $revision = $this->index()?->revision();
        $cached = $this->cache()->get($key);

        if ($revision !== null && is_array($cached) && ($cached['revision'] ?? null) === $revision && is_array($cached['fields'] ?? null)) {
            $fields = $cached['fields'];
        } else {
            $content = $this->disk()->get($path);
            $fields = $content === null ? null : Data::decode($content, 'txt');

            if ($fields !== null && $revision !== null) {
                $this->cache()->set($key, ['revision' => $revision, 'fields' => $fields]);
            }
        }

        $this->remember($path, $fields);

        return $fields;
    }

    /**
     * @param  array<string, string>  $fields
     */
    protected function store(string $path, array $fields): void
    {
        $visibility = Config::visibility($this->root(), $path, $this->model->kirby());
        $content = Data::encode($fields, 'txt');

        if ($this->disk()->put($path, $content, ['visibility' => $visibility]) !== true) {
            throw new Exception(message: 'Could not write the content file "'.$path.'" to the disk');
        }

        $this->index()?->put($path, strlen($content));

        if (($revision = $this->index()?->revision()) !== null) {
            $this->cache()->set($this->cacheKey($path), ['revision' => $revision, 'fields' => $fields]);
        }

        $this->remember($path, $fields);
    }

    protected function index(): ?Index
    {
        $index = Index::of($this->root(), $this->model->kirby());

        return $index?->disk() === $this->disk() ? $index : null;
    }

    protected function cache(): Cache
    {
        return $this->model->kirby()->cache('beebmx.storage.content');
    }

    protected function cacheKey(string $path): string
    {
        return ($this->disk()->name() ?? 'disk').'/'.$path;
    }

    protected function forget(string $path): void
    {
        $this->cache()->remove($this->cacheKey($path));

        $memory = static::memory($this->disk());
        unset($memory[$path]);
        static::$memory[$this->disk()] = $memory;
    }

    /**
     * @param  array<string, string>|null  $fields
     */
    protected function remember(string $path, ?array $fields): void
    {
        $memory = static::memory($this->disk());
        $memory[$path] = $fields;
        static::$memory[$this->disk()] = $memory;
    }

    /**
     * @return array<string, array<string, string>|null>
     */
    protected static function memory(Filesystem $disk): array
    {
        static::$memory ??= new WeakMap;

        return static::$memory[$disk] ?? [];
    }
}
