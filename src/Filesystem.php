<?php

namespace Beebmx\KirbyStorage;

use Closure;
use DateTimeInterface;
use Kirby\Cms\File as CmsFile;
use Kirby\Filesystem\F;
use Kirby\Filesystem\File as KirbyFile;
use Kirby\Http\Response;
use Kirby\Toolkit\Str;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\StorageAttributes;
use League\Flysystem\UnableToGeneratePublicUrl;
use League\Flysystem\UnableToGenerateTemporaryUrl;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Throwable;

class Filesystem
{
    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        protected FilesystemOperator $driver,
        protected array $config = [],
        protected ?string $name = null,
    ) {}

    /*
    |--------------------------------------------------------------------------
    | Information
    |--------------------------------------------------------------------------
    */

    public function name(): ?string
    {
        return $this->name;
    }

    public function config(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return $this->config;
        }

        return $this->config[$key] ?? $default;
    }

    public function driverName(): ?string
    {
        $driver = $this->config['driver'] ?? null;

        return is_string($driver) ? $driver : null;
    }

    public function getDriver(): FilesystemOperator
    {
        return $this->driver;
    }

    public function isLocal(): bool
    {
        return $this->driverName() === 'local';
    }

    public function path(string $path = ''): string
    {
        $path = $this->normalize($path);

        if ($this->isLocal() === false || ($root = $this->config['root'] ?? null) === null) {
            return $path;
        }

        return rtrim($root, '/\\').($path === '' ? '' : DIRECTORY_SEPARATOR.$path);
    }

    /*
    |--------------------------------------------------------------------------
    | Reading
    |--------------------------------------------------------------------------
    */

    public function exists(string $path): bool
    {
        return $this->driver->has($this->normalize($path));
    }

    public function missing(string $path): bool
    {
        return $this->exists($path) === false;
    }

    public function fileExists(string $path): bool
    {
        return $this->driver->fileExists($this->normalize($path));
    }

    public function fileMissing(string $path): bool
    {
        return $this->fileExists($path) === false;
    }

    public function directoryExists(string $path): bool
    {
        return $this->driver->directoryExists($this->normalize($path));
    }

    public function directoryMissing(string $path): bool
    {
        return $this->directoryExists($path) === false;
    }

    public function get(string $path): ?string
    {
        try {
            return $this->driver->read($this->normalize($path));
        } catch (FilesystemException $e) {
            $this->throwIfEnabled($e);

            return null;
        }
    }

    public function json(string $path, int $flags = 0): ?array
    {
        $content = $this->get($path);

        if ($content === null) {
            return null;
        }

        $data = json_decode($content, true, 512, $flags);

        return is_array($data) ? $data : null;
    }

    /**
     * @return resource|null
     */
    public function readStream(string $path)
    {
        try {
            return $this->driver->readStream($this->normalize($path));
        } catch (FilesystemException $e) {
            $this->throwIfEnabled($e);

            return null;
        }
    }

    public function size(string $path): int
    {
        return $this->driver->fileSize($this->normalize($path));
    }

    public function lastModified(string $path): int
    {
        return $this->driver->lastModified($this->normalize($path));
    }

    public function mimeType(string $path): string|false
    {
        try {
            return $this->driver->mimeType($this->normalize($path));
        } catch (FilesystemException $e) {
            $this->throwIfEnabled($e);

            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function checksum(string $path, array $options = []): string|false
    {
        try {
            return $this->driver->checksum($this->normalize($path), $options);
        } catch (FilesystemException $e) {
            $this->throwIfEnabled($e);

            return false;
        }
    }

    public function getVisibility(string $path): string
    {
        return $this->driver->visibility($this->normalize($path));
    }

    /*
    |--------------------------------------------------------------------------
    | Writing
    |--------------------------------------------------------------------------
    */

    /**
     * @param  array<string, mixed>|string  $options  Write options or the visibility
     */
    public function put(string $path, mixed $contents, array|string $options = []): string|bool
    {
        $options = is_string($options) ? ['visibility' => $options] : $options;

        if ($contents instanceof CmsFile || $contents instanceof KirbyFile) {
            return $this->putFile($path, $contents, $options);
        }

        try {
            if (is_resource($contents)) {
                $this->driver->writeStream($this->normalize($path), $contents, $options);
            } else {
                $this->driver->write($this->normalize($path), (string) $contents, $options);
            }
        } catch (FilesystemException $e) {
            $this->throwIfEnabled($e);

            return false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>|string  $options
     */
    public function putJson(string $path, mixed $data, array|string $options = [], int $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE): bool
    {
        return $this->put($path, json_encode($data, $flags | JSON_THROW_ON_ERROR), $options) === true;
    }

    /**
     * @param  string|CmsFile|KirbyFile  $file  An absolute path, a Kirby file or a Kirby asset
     * @param  array<string, mixed>|string  $options
     */
    public function putFile(string $directory, string|CmsFile|KirbyFile $file, array|string $options = []): string|false
    {
        $root = $this->rootOf($file);
        $extension = F::extension($root);
        $name = Str::random(40, 'alphaNum').($extension !== '' ? '.'.strtolower($extension) : '');

        return $this->putFileAs($directory, $file, $name, $options);
    }

    /**
     * @param  string|CmsFile|KirbyFile  $file  An absolute path, a Kirby file or a Kirby asset
     * @param  array<string, mixed>|string  $options
     */
    public function putFileAs(string $directory, string|CmsFile|KirbyFile $file, ?string $name = null, array|string $options = []): string|false
    {
        $root = $this->rootOf($file);
        $name ??= basename($root);
        $path = trim($this->normalize($directory).'/'.$name, '/');

        $stream = is_file($root) && is_readable($root) ? fopen($root, 'rb') : false;

        if ($stream === false) {
            $this->throwIfEnabled(new RuntimeException('The file "'.$root.'" can\'t be read.'));

            return false;
        }

        try {
            $result = $this->put($path, $stream, $options);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return $result === true ? $path : false;
    }

    /**
     * @param  resource  $resource
     * @param  array<string, mixed>  $options
     */
    public function writeStream(string $path, $resource, array $options = []): bool
    {
        return $this->put($path, $resource, $options) === true;
    }

    public function prepend(string $path, string $data, string $separator = PHP_EOL): bool
    {
        if ($this->fileExists($path)) {
            return $this->put($path, $data.$separator.$this->get($path)) === true;
        }

        return $this->put($path, $data) === true;
    }

    public function append(string $path, string $data, string $separator = PHP_EOL): bool
    {
        if ($this->fileExists($path)) {
            return $this->put($path, $this->get($path).$separator.$data) === true;
        }

        return $this->put($path, $data) === true;
    }

    public function setVisibility(string $path, string $visibility): bool
    {
        try {
            $this->driver->setVisibility($this->normalize($path), $visibility);
        } catch (FilesystemException $e) {
            $this->throwIfEnabled($e);

            return false;
        }

        return true;
    }

    /**
     * @param  string|array<int, string>  $paths
     */
    public function delete(string|array ...$paths): bool
    {
        $paths = array_merge(...array_map(fn ($path) => (array) $path, $paths));
        $success = true;

        foreach ($paths as $path) {
            try {
                $this->driver->delete($this->normalize($path));
            } catch (FilesystemException $e) {
                $this->throwIfEnabled($e);

                $success = false;
            }
        }

        return $success;
    }

    /**
     * @param  array<string, mixed>|string  $options  The options of the copy, or its visibility
     */
    public function copy(string $from, string $to, array|string $options = []): bool
    {
        $options = is_string($options) ? ['visibility' => $options] : $options;

        try {
            $this->driver->copy($this->normalize($from), $this->normalize($to), $options);
        } catch (FilesystemException $e) {
            $this->throwIfEnabled($e);

            return false;
        }

        return true;
    }

    public function move(string $from, string $to): bool
    {
        try {
            $this->driver->move($this->normalize($from), $this->normalize($to));
        } catch (FilesystemException $e) {
            $this->throwIfEnabled($e);

            return false;
        }

        return true;
    }

    /*
    |--------------------------------------------------------------------------
    | Directories
    |--------------------------------------------------------------------------
    */

    /**
     * @return array<int, string>
     */
    public function files(?string $directory = null, bool $recursive = false): array
    {
        return $this->paths($directory, $recursive, fn (StorageAttributes $item) => $item->isFile());
    }

    /**
     * @return array<int, string>
     */
    public function allFiles(?string $directory = null): array
    {
        return $this->files($directory, true);
    }

    /**
     * @return array<int, string>
     */
    public function directories(?string $directory = null, bool $recursive = false): array
    {
        return $this->paths($directory, $recursive, fn (StorageAttributes $item) => $item->isDir());
    }

    /**
     * @return array<int, string>
     */
    public function allDirectories(?string $directory = null): array
    {
        return $this->directories($directory, true);
    }

    /**
     * @return array<int, StorageAttributes>
     */
    public function listContents(?string $directory = null, bool $recursive = false): array
    {
        try {
            return $this->driver
                ->listContents($this->normalize($directory ?? ''), $recursive)
                ->sortByPath()
                ->toArray();
        } catch (FilesystemException $e) {
            $this->throwIfEnabled($e);

            return [];
        }
    }

    public function makeDirectory(string $path): bool
    {
        try {
            $this->driver->createDirectory($this->normalize($path));
        } catch (FilesystemException $e) {
            $this->throwIfEnabled($e);

            return false;
        }

        return true;
    }

    public function deleteDirectory(string $directory): bool
    {
        try {
            $this->driver->deleteDirectory($this->normalize($directory));
        } catch (FilesystemException $e) {
            $this->throwIfEnabled($e);

            return false;
        }

        return true;
    }

    public function copyDirectory(string $from, string $to, bool $recursive = true): bool
    {
        return $this->transferDirectory($from, $to, $recursive, 'copy');
    }

    public function moveDirectory(string $from, string $to): bool
    {
        $success = $this->transferDirectory($from, $to, true, 'move');

        if ($success === true && $this->directoryExists($from)) {
            $this->deleteDirectory($from);
        }

        return $success;
    }

    /*
    |--------------------------------------------------------------------------
    | URLs and responses
    |--------------------------------------------------------------------------
    */

    /**
     * @throws RuntimeException if the disk has no URL
     */
    public function url(string $path): string
    {
        $path = $this->normalize($path);

        if (is_string($url = $this->config['url'] ?? null) && $url !== '') {
            return $this->concatPathToUrl($url, $path);
        }

        try {
            return $this->driver->publicUrl($path);
        } catch (UnableToGeneratePublicUrl $e) {
            throw new RuntimeException('The "'.($this->name ?? 'unnamed').'" disk has no URL, set its `url` option.', previous: $e);
        }
    }

    public function hasUrl(): bool
    {
        if (is_string($url = $this->config['url'] ?? null) && $url !== '') {
            return true;
        }

        try {
            $this->driver->publicUrl('');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $options
     *
     * @throws RuntimeException if the disk can't generate temporary URLs
     */
    public function temporaryUrl(string $path, DateTimeInterface $expiration, array $options = []): string
    {
        if (($generator = $this->config['temporary_url'] ?? null) instanceof Closure) {
            return $generator($this->normalize($path), $expiration, $options);
        }

        try {
            return $this->driver->temporaryUrl($this->normalize($path), $expiration, $options);
        } catch (UnableToGenerateTemporaryUrl $e) {
            throw new RuntimeException('The "'.($this->name ?? 'unnamed').'" disk doesn\'t support temporary URLs.', previous: $e);
        }
    }

    /**
     * @param  array<string, string>  $headers
     */
    public function response(string $path, ?string $name = null, array $headers = [], string $disposition = 'inline'): Response
    {
        $contents = $this->get($path);

        if ($contents === null) {
            return new Response('Not found', 'text/plain', 404);
        }

        $name ??= basename($path);
        $type = $this->mimeType($path) ?: 'application/octet-stream';
        $fallback = Str::slug(F::name($name)).(F::extension($name) !== '' ? '.'.F::extension($name) : '');

        return new Response($contents, $type, 200, [
            'Content-Length' => (string) strlen($contents),
            'Content-Disposition' => $disposition.'; filename="'.$fallback.'"; filename*=UTF-8\'\''.rawurlencode($name),
            ...$headers,
        ]);
    }

    /**
     * @param  array<string, string>  $headers
     */
    public function download(string $path, ?string $name = null, array $headers = []): Response
    {
        return $this->response($path, $name, $headers, 'attachment');
    }

    /*
    |--------------------------------------------------------------------------
    | Testing
    |--------------------------------------------------------------------------
    */

    /**
     * @param  string|array<int, string>  $path
     */
    public function assertExists(string|array $path, ?string $content = null): static
    {
        foreach ((array) $path as $item) {
            Assert::assertTrue($this->exists($item), 'Unable to find a file or directory at path ['.$item.'].');

            if ($content !== null) {
                Assert::assertSame($content, $this->get($item), 'File or directory ['.$item.'] was found, but content ['.$this->get($item).'] does not match ['.$content.'].');
            }
        }

        return $this;
    }

    /**
     * @param  string|array<int, string>  $path
     */
    public function assertMissing(string|array $path): static
    {
        foreach ((array) $path as $item) {
            Assert::assertFalse($this->exists($item), 'Found unexpected file or directory at path ['.$item.'].');
        }

        return $this;
    }

    public function assertDirectoryEmpty(string $path): static
    {
        Assert::assertEmpty($this->allFiles($path), 'Directory ['.$path.'] is not empty.');

        return $this;
    }

    public function assertCount(string $path, int $count, bool $recursive = false): static
    {
        Assert::assertCount($count, $this->files($path, $recursive), 'Directory ['.$path.'] does not contain ['.$count.'] files.');

        return $this;
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    public function normalize(string $path): string
    {
        return trim(str_replace('\\', '/', $path), '/');
    }

    protected function concatPathToUrl(string $url, string $path): string
    {
        if ($path === '') {
            return rtrim($url, '/');
        }

        return rtrim($url, '/').'/'.implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /**
     * @return array<int, string>
     */
    protected function paths(?string $directory, bool $recursive, Closure $filter): array
    {
        $items = array_filter($this->listContents($directory, $recursive), $filter);

        return array_values(array_map(fn (StorageAttributes $item) => $item->path(), $items));
    }

    protected function rootOf(string|CmsFile|KirbyFile $file): string
    {
        return is_string($file) ? $file : $file->root();
    }

    protected function shouldThrow(): bool
    {
        return ($this->config['throw'] ?? false) === true;
    }

    protected function throwIfEnabled(Throwable $e): void
    {
        if ($this->shouldThrow()) {
            throw $e;
        }
    }

    protected function transferDirectory(string $from, string $to, bool $recursive, string $method): bool
    {
        $from = $this->normalize($from);
        $to = $this->normalize($to);

        if ($from === $to) {
            return true;
        }

        $success = true;

        foreach ($this->files($from, $recursive) as $file) {
            $target = $to.'/'.ltrim(substr($file, strlen($from)), '/');

            if ($this->{$method}($file, ltrim($target, '/')) === false) {
                $success = false;
            }
        }

        return $success;
    }

    /**
     * @param  array<int, mixed>  $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->driver->{$method}(...$parameters);
    }
}
