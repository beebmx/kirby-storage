<?php

namespace Beebmx\KirbyStorage\Content;

use Beebmx\KirbyStorage\Config;
use Beebmx\KirbyStorage\Filesystem;
use Beebmx\KirbyStorage\Path;
use Kirby\Cache\Cache;
use Kirby\Cms\App;
use League\Flysystem\FileAttributes;
use Throwable;
use WeakMap;

class Index
{
    /**
     * The indexes of the request, by disk and root
     *
     * @var WeakMap<Filesystem, array<string, static>>|null
     */
    protected static ?WeakMap $instances = null;

    /**
     * @var array<string, array<string, array{size: int, modified: int}|null>>|null
     */
    protected ?array $entries = null;

    protected ?string $revision = null;

    public function __construct(
        protected Filesystem $disk,
        protected string $root,
        protected App $kirby,
    ) {}

    public static function of(string $root, ?App $kirby = null): ?static
    {
        $kirby ??= App::instance();

        if (($disk = Config::storageOf($root, $kirby)) === null) {
            return null;
        }

        static::$instances ??= new WeakMap;
        $indexes = static::$instances[$disk] ?? [];

        if (isset($indexes[$root]) === false || $indexes[$root]->kirby !== $kirby) {
            $indexes[$root] = new static($disk, $root, $kirby);
            static::$instances[$disk] = $indexes;
        }

        return $indexes[$root];
    }

    public static function flush(): void
    {
        foreach (static::$instances ?? [] as $indexes) {
            foreach ($indexes as $index) {
                $index->entries = null;
            }
        }
    }

    public static function reset(): void
    {
        static::$instances = null;
    }

    public function disk(): Filesystem
    {
        return $this->disk;
    }

    public function path(): string
    {
        return Path::root($this->root, $this->kirby);
    }

    public function pathOf(string $local): string
    {
        return Path::of($local, $this->root, $this->kirby);
    }

    /**
     * @return array<string, array{size: int, modified: int}|null>
     */
    public function entries(string $directory): array
    {
        return $this->load()[Path::join($directory)] ?? [];
    }

    public function isDirectory(string $directory): bool
    {
        return array_key_exists(Path::join($directory), $this->load());
    }

    /**
     * @return array{size: int, modified: int}|null
     */
    public function file(string $path): ?array
    {
        $path = Path::join($path);

        return $this->entries(dirname($path) === '.' ? '' : dirname($path))[basename($path)] ?? null;
    }

    public function read(string $path, bool $cache = true): ?string
    {
        $path = Path::join($path);

        if ($this->file($path) === null) {
            return null;
        }

        if ($cache === false) {
            return $this->disk->get($path);
        }

        $key = $this->cacheKey().'#'.$path;
        $cached = $this->cache()->get($key);

        if (is_array($cached) && ($cached['revision'] ?? null) === $this->revision() && is_string($cached['contents'] ?? null)) {
            return $cached['contents'];
        }

        $contents = $this->disk->get($path);

        if ($contents !== null) {
            $this->cache()->set($key, ['revision' => $this->revision(), 'contents' => $contents]);
        }

        return $contents;
    }

    public function put(string $path, int $size, ?int $modified = null): void
    {
        $this->load();
        $this->add(Path::join($path), ['size' => $size, 'modified' => $modified ?? time()]);
        $this->touch();
    }

    public function forget(string $path): void
    {
        $path = Path::join($path);
        $directory = dirname($path) === '.' ? '' : dirname($path);

        $this->load();
        unset($this->entries[$directory][basename($path)]);

        // folders without files don't exist anymore
        while ($directory !== $this->path() && ($this->entries[$directory] ?? []) === []) {
            unset($this->entries[$directory]);

            $parent = dirname($directory) === '.' ? '' : dirname($directory);
            unset($this->entries[$parent][basename($directory)]);
            $directory = $parent;
        }

        $this->touch();
    }

    public function revision(): string
    {
        if ($this->revision !== null) {
            return $this->revision;
        }

        $revision = $this->disk->fileExists($this->revisionPath())
            ? $this->disk->get($this->revisionPath())
            : null;

        if (is_string($revision) && ($revision = trim($revision)) !== '') {
            return $this->revision = $revision;
        }

        return $this->touch();
    }

    public function touch(): string
    {
        $this->replaceRevision();

        return $this->revision;
    }

    public function refresh(): bool
    {
        $this->entries = null;

        return $this->replaceRevision();
    }

    /**
     * @return array<string, array<string, array{size: int, modified: int}|null>>
     */
    protected function load(): array
    {
        if ($this->entries !== null) {
            return $this->entries;
        }

        $revision = $this->revision();
        $cached = $this->cache()->get($this->cacheKey());

        if (is_array($cached) && ($cached['revision'] ?? null) === $revision && is_array($cached['entries'] ?? null)) {
            return $this->entries = $cached['entries'];
        }

        $this->entries = $this->list();
        $this->cache()->set($this->cacheKey(), ['revision' => $revision, 'entries' => $this->entries]);

        return $this->entries;
    }

    /**
     * @return array<string, array<string, array{size: int, modified: int}|null>>
     */
    protected function list(): array
    {
        $root = $this->path();
        $this->entries = [$root => []];

        foreach ($this->disk->listContents($root, true) as $item) {
            $path = Path::join($item->path());

            if ($path === $this->revisionPath()) {
                continue;
            }

            // folders only exist with files, as in object storages like S3
            if ($item instanceof FileAttributes) {
                $this->add($path, [
                    'size' => $this->attribute(fn () => $item->fileSize() ?? $this->disk->size($path)),
                    'modified' => $this->attribute(fn () => $item->lastModified() ?? $this->disk->lastModified($path)),
                ]);
            }
        }

        return $this->entries;
    }

    /**
     * @param  array{size: int, modified: int}|null  $entry
     */
    protected function add(string $path, ?array $entry): void
    {
        $root = $this->path();

        while ($path !== $root && str_starts_with($path, $root === '' ? '' : $root.'/')) {
            $directory = dirname($path) === '.' ? '' : dirname($path);

            if ($entry === null) {
                $this->entries[$path] ??= [];
            }

            $this->entries[$directory][basename($path)] = $entry;

            $path = $directory;
            $entry = null;
        }
    }

    protected function attribute(callable $callback): int
    {
        try {
            return (int) $callback();
        } catch (Throwable) {
            return 0;
        }
    }

    protected function replaceRevision(): bool
    {
        $this->revision = bin2hex(random_bytes(8));

        try {
            return $this->disk->put($this->revisionPath(), $this->revision, ['visibility' => 'private']) === true;
        } catch (Throwable) {
            // a read-only disk keeps its revision
            return false;
        }
    }

    protected function revisionPath(): string
    {
        return Path::join($this->path(), '.revision');
    }

    protected function cache(): Cache
    {
        return $this->kirby->cache('beebmx.storage.index');
    }

    protected function cacheKey(): string
    {
        return ($this->disk->name() ?? 'disk').'/'.$this->path();
    }
}
