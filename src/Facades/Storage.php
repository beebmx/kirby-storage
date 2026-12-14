<?php

namespace Beebmx\KirbyStorage\Facades;

use Beebmx\KirbyStorage\Filesystem;
use Beebmx\KirbyStorage\StorageManager;
use Closure;
use DateTimeInterface;
use Kirby\Cms\App;
use Kirby\Http\Response;
use League\Flysystem\FilesystemOperator;

/**
 * Static access to the disks of the site
 *
 * @method static Filesystem drive(string|null $name = null)
 * @method static Filesystem build(array|string $config)
 * @method static string getDefaultDriver()
 * @method static array names()
 * @method static bool has(string $name)
 * @method static array getConfig(string $name)
 * @method static StorageManager set(string $name, Filesystem|FilesystemOperator $disk)
 * @method static StorageManager forgetDisk(string|array|null $names = null)
 * @method static StorageManager extend(string $driver, Closure $callback)
 * @method static bool isKirbyRoot(string|Filesystem|null $disk, string $root)
 * @method static Filesystem kirbyDisk()
 * @method static Filesystem persistentFake(string|null $name = null, array $config = [])
 * @method static string path(string $path = '')
 * @method static bool exists(string $path)
 * @method static bool missing(string $path)
 * @method static bool fileExists(string $path)
 * @method static bool fileMissing(string $path)
 * @method static bool directoryExists(string $path)
 * @method static bool directoryMissing(string $path)
 * @method static string|null get(string $path)
 * @method static array|null json(string $path, int $flags = 0)
 * @method static resource|null readStream(string $path)
 * @method static int size(string $path)
 * @method static int lastModified(string $path)
 * @method static string|false mimeType(string $path)
 * @method static string|false checksum(string $path, array $options = [])
 * @method static string getVisibility(string $path)
 * @method static string|bool put(string $path, mixed $contents, array|string $options = [])
 * @method static bool putJson(string $path, mixed $data, array|string $options = [], int $flags = 0)
 * @method static string|false putFile(string $directory, mixed $file, array|string $options = [])
 * @method static string|false putFileAs(string $directory, mixed $file, string|null $name = null, array|string $options = [])
 * @method static bool writeStream(string $path, resource $resource, array $options = [])
 * @method static bool prepend(string $path, string $data, string $separator = "\n")
 * @method static bool append(string $path, string $data, string $separator = "\n")
 * @method static bool setVisibility(string $path, string $visibility)
 * @method static bool delete(string|array ...$paths)
 * @method static bool copy(string $from, string $to)
 * @method static bool move(string $from, string $to)
 * @method static array files(string|null $directory = null, bool $recursive = false)
 * @method static array allFiles(string|null $directory = null)
 * @method static array directories(string|null $directory = null, bool $recursive = false)
 * @method static array allDirectories(string|null $directory = null)
 * @method static array listContents(string|null $directory = null, bool $recursive = false)
 * @method static bool makeDirectory(string $path)
 * @method static bool deleteDirectory(string $directory)
 * @method static bool copyDirectory(string $from, string $to, bool $recursive = true)
 * @method static bool moveDirectory(string $from, string $to)
 * @method static string url(string $path)
 * @method static bool hasUrl()
 * @method static string temporaryUrl(string $path, DateTimeInterface $expiration, array $options = [])
 * @method static Response response(string $path, string|null $name = null, array $headers = [], string $disposition = 'inline')
 * @method static Response download(string $path, string|null $name = null, array $headers = [])
 *
 * @see StorageManager
 * @see Filesystem
 */
class Storage
{
    protected static ?StorageManager $manager = null;

    public static function manager(?App $kirby = null): StorageManager
    {
        $kirby ??= App::instance();

        if (static::$manager === null || static::$manager->kirby() !== $kirby) {
            static::$manager = new StorageManager($kirby);
        }

        return static::$manager;
    }

    public static function disk(?string $name = null): Filesystem
    {
        return static::manager()->disk($name);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fake(?string $name = null, array $config = []): Filesystem
    {
        return static::manager()->fake($name, $config);
    }

    public static function flush(): void
    {
        static::$manager = null;
    }

    public static function swap(StorageManager $manager): void
    {
        static::$manager = $manager;
    }

    /**
     * @param  array<int, mixed>  $arguments
     */
    public static function __callStatic(string $method, array $arguments): mixed
    {
        return static::manager()->{$method}(...$arguments);
    }
}
