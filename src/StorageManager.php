<?php

namespace Beebmx\KirbyStorage;

use Aws\S3\S3Client;
use Closure;
use InvalidArgumentException;
use Kirby\Cms\App;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;
use League\Flysystem\AwsS3V3\PortableVisibilityConverter as AwsS3PortableVisibilityConverter;
use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Ftp\FtpAdapter;
use League\Flysystem\Ftp\FtpConnectionOptions;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\PathPrefixing\PathPrefixedAdapter;
use League\Flysystem\PhpseclibV3\SftpAdapter;
use League\Flysystem\PhpseclibV3\SftpConnectionProvider;
use League\Flysystem\ReadOnly\ReadOnlyFilesystemAdapter;
use League\Flysystem\UnixVisibility\PortableVisibilityConverter;
use League\Flysystem\Visibility;
use RuntimeException;
use WeakMap;

class StorageManager
{
    /**
     * @var array<string, Filesystem>
     */
    protected array $disks = [];

    /**
     * @var array<string, Closure>
     */
    protected static array $customDrivers = [];

    /**
     * @var WeakMap<Filesystem, array<string, bool>>
     */
    protected WeakMap $kirbyRoots;

    protected ?Filesystem $kirbyDisk = null;

    public function __construct(protected App $kirby)
    {
        $this->kirbyRoots = new WeakMap;
    }

    public function kirby(): App
    {
        return $this->kirby;
    }

    public function disk(?string $name = null): Filesystem
    {
        $name ??= $this->getDefaultDriver();

        return $this->disks[$name] ??= $this->resolve($name);
    }

    public function drive(?string $name = null): Filesystem
    {
        return $this->disk($name);
    }

    /**
     * @param  array<string, mixed>|string  $config  A configuration or the root of a local disk
     */
    public function build(array|string $config): Filesystem
    {
        if (is_string($config)) {
            $config = ['driver' => 'local', 'root' => $config];
        }

        return $this->createDisk($config, 'ondemand');
    }

    public function getDefaultDriver(): string
    {
        $default = $this->kirby->option('beebmx.storage.default', 'local');

        return is_string($default) && $default !== '' ? $default : 'local';
    }

    /**
     * @return array<int, string>
     */
    public function names(): array
    {
        return array_keys($this->disksConfig());
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->disksConfig()) || array_key_exists($name, $this->disks);
    }

    /**
     * @return array<string, mixed>
     */
    public function getConfig(string $name): array
    {
        $config = $this->disksConfig()[$name] ?? null;

        if (is_array($config) === false) {
            throw new InvalidArgumentException('The disk "'.$name.'" is not configured.');
        }

        return $this->withDefaults($config);
    }

    public function set(string $name, Filesystem|FilesystemOperator $disk): static
    {
        if ($disk instanceof FilesystemOperator) {
            $disk = new Filesystem($disk, ['driver' => 'custom'], $name);
        }

        $this->disks[$name] = $disk;

        return $this;
    }

    /**
     * @param  string|array<int, string>|null  $names
     */
    public function forgetDisk(string|array|null $names = null): static
    {
        if ($names === null) {
            $this->disks = [];

            return $this;
        }

        foreach ((array) $names as $name) {
            unset($this->disks[$name]);
        }

        return $this;
    }

    public function extend(string $driver, Closure $callback): static
    {
        static::$customDrivers[$driver] = $callback;

        return $this;
    }

    public static function flushDrivers(): void
    {
        static::$customDrivers = [];
    }

    public function isKirbyRoot(string|Filesystem|null $disk, string $root): bool
    {
        $disk = $disk instanceof Filesystem ? $disk : $this->disk($disk);
        $checked = $this->kirbyRoots[$disk] ?? [];

        if (array_key_exists($root, $checked)) {
            return $checked[$root];
        }

        $location = $disk->isLocal() && is_string($disk->config('root'))
            ? rtrim($disk->config('root'), '/\\').'/'.Path::join(is_string($disk->config('prefix')) ? $disk->config('prefix') : '', Path::root($root, $this->kirby))
            : null;

        $checked[$root] = $location !== null
            && is_string($kirbyRoot = $this->kirby->root($root))
            && $this->realpath($location) === $this->realpath($kirbyRoot);

        $this->kirbyRoots[$disk] = $checked;

        return $checked[$root];
    }

    public function kirbyDisk(): Filesystem
    {
        return $this->kirbyDisk ??= $this->createDisk(['driver' => 'local', 'root' => Path::base($this->kirby)], 'kirby');
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public function fake(?string $name = null, array $config = []): Filesystem
    {
        $name ??= $this->getDefaultDriver();
        $root = $this->kirby->root('cache').'/beebmx-storage/testing/'.$name;

        if (is_dir($root)) {
            (new Filesystem(new Flysystem(new LocalFilesystemAdapter($root)), ['driver' => 'local', 'root' => $root]))->deleteDirectory('');
        }

        $disk = $this->createDisk(['driver' => 'local', 'root' => $root, 'throw' => false, ...$config], $name);
        $this->disks[$name] = $disk;

        return $disk;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public function persistentFake(?string $name = null, array $config = []): Filesystem
    {
        $name ??= $this->getDefaultDriver();
        $root = $this->kirby->root('cache').'/beebmx-storage/testing/'.$name;

        return $this->disks[$name] = $this->createDisk(['driver' => 'local', 'root' => $root, ...$config], $name);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public function createDisk(array $config, string $name = 'ondemand'): Filesystem
    {
        $config = $this->withDefaults($config);
        $driver = $config['driver'] ?? null;

        $result = match (true) {
            $driver instanceof Closure => $driver($config, $this->kirby),
            is_string($driver) && isset(static::$customDrivers[$driver]) => static::$customDrivers[$driver]($config, $this->kirby),
            $driver === 'local' => $this->createLocalAdapter($config),
            $driver === 'memory' => $this->createMemoryAdapter(),
            $driver === 's3' => $this->createS3Adapter($config),
            $driver === 'ftp' => $this->createFtpAdapter($config),
            $driver === 'sftp' => $this->createSftpAdapter($config),
            $driver === 'scoped' => $this->createScopedAdapter($config),
            default => throw new InvalidArgumentException('The driver "'.(is_string($driver) ? $driver : get_debug_type($driver)).'" of the disk "'.$name.'" is not supported.'),
        };

        if ($result instanceof Filesystem) {
            return $result;
        }

        if ($result instanceof FilesystemOperator) {
            return new Filesystem($result, $config, $name);
        }

        if ($result instanceof FilesystemAdapter === false) {
            throw new InvalidArgumentException('The driver of the disk "'.$name.'" must return a Flysystem adapter.');
        }

        return new Filesystem($this->createFlysystem($result, $config), $config, $name);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function createFlysystem(FilesystemAdapter $adapter, array $config): FilesystemOperator
    {
        if (($config['read-only'] ?? false) === true) {
            $this->ensurePackage(ReadOnlyFilesystemAdapter::class, 'league/flysystem-read-only', 'read-only option');
            $adapter = new ReadOnlyFilesystemAdapter($adapter);
        }

        if (is_string($prefix = $config['prefix'] ?? null) && trim($prefix, '/') !== '' && ($config['driver'] ?? null) !== 'scoped') {
            $this->ensurePackage(PathPrefixedAdapter::class, 'league/flysystem-path-prefixing', 'prefix option');
            $adapter = new PathPrefixedAdapter($adapter, trim($prefix, '/'));
        }

        $options = array_intersect_key($config, array_flip([
            'directory_visibility',
            'disable_asserts',
            'public_url',
            'retain_visibility',
            'temporary_url',
            'visibility',
        ]));

        $options['allow_relative_path_traversal'] = false;

        if (isset($options['temporary_url']) && $options['temporary_url'] instanceof Closure) {
            unset($options['temporary_url']);
        }

        return new Flysystem($adapter, $options);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function createLocalAdapter(array $config): FilesystemAdapter
    {
        $links = ($config['links'] ?? null) === 'skip'
            ? LocalFilesystemAdapter::SKIP_LINKS
            : LocalFilesystemAdapter::DISALLOW_LINKS;

        return new LocalFilesystemAdapter(
            location: $config['root'],
            visibility: PortableVisibilityConverter::fromArray(
                $config['permissions'] ?? [],
                $config['directory_visibility'] ?? $config['visibility'] ?? Visibility::PRIVATE,
            ),
            writeFlags: ($config['lock'] ?? true) ? LOCK_EX : 0,
            linkHandling: $links,
            lazyRootCreation: true,
        );
    }

    protected function createMemoryAdapter(): FilesystemAdapter
    {
        $this->ensurePackage(InMemoryFilesystemAdapter::class, 'league/flysystem-memory', 'memory driver');

        return new InMemoryFilesystemAdapter;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function createS3Adapter(array $config): FilesystemAdapter
    {
        $this->ensurePackage(AwsS3V3Adapter::class, 'league/flysystem-aws-s3-v3', 's3 driver');

        $client = $config['client'] ?? null;

        if ($client instanceof S3Client === false) {
            $options = [
                'version' => 'latest',
                ...array_diff_key($config, array_flip([
                    'driver', 'key', 'secret', 'token', 'bucket', 'root', 'prefix', 'url', 'visibility',
                    'throw', 'options', 'stream_reads', 'read-only', 'client', 'temporary_url',
                ])),
            ];

            if (! empty($config['key']) && ! empty($config['secret'])) {
                $options['credentials'] = array_filter([
                    'key' => $config['key'],
                    'secret' => $config['secret'],
                    'token' => $config['token'] ?? null,
                ]);
            }

            $client = new S3Client($options);
        }

        return new AwsS3V3Adapter(
            client: $client,
            bucket: (string) ($config['bucket'] ?? ''),
            prefix: trim((string) ($config['root'] ?? ''), '/'),
            visibility: new AwsS3PortableVisibilityConverter($config['visibility'] ?? Visibility::PUBLIC),
            options: $config['options'] ?? [],
            streamReads: $config['stream_reads'] ?? false,
        );
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function createFtpAdapter(array $config): FilesystemAdapter
    {
        $this->ensurePackage(FtpAdapter::class, 'league/flysystem-ftp', 'ftp driver');

        $options = array_diff_key($config, array_flip(['driver', 'url', 'throw', 'read-only', 'prefix', 'visibility']));
        $options['root'] ??= '';

        return new FtpAdapter(FtpConnectionOptions::fromArray($options));
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function createSftpAdapter(array $config): FilesystemAdapter
    {
        $this->ensurePackage(SftpAdapter::class, 'league/flysystem-sftp-v3', 'sftp driver');

        $provider = SftpConnectionProvider::fromArray([
            'host' => $config['host'] ?? null,
            'username' => $config['username'] ?? null,
            'password' => $config['password'] ?? null,
            'privateKey' => $config['privateKey'] ?? null,
            'passphrase' => $config['passphrase'] ?? null,
            'port' => $config['port'] ?? 22,
            'useAgent' => $config['useAgent'] ?? false,
            'timeout' => $config['timeout'] ?? 10,
            'maxTries' => $config['maxTries'] ?? 4,
            'hostFingerprint' => $config['hostFingerprint'] ?? null,
        ]);

        return new SftpAdapter(
            $provider,
            $config['root'] ?? '/',
            PortableVisibilityConverter::fromArray($config['permissions'] ?? [], $config['directory_visibility'] ?? $config['visibility'] ?? Visibility::PRIVATE),
        );
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function createScopedAdapter(array $config): FilesystemAdapter
    {
        $this->ensurePackage(PathPrefixedAdapter::class, 'league/flysystem-path-prefixing', 'scoped driver');

        if (is_string($parent = $config['disk'] ?? null) === false || $parent === '') {
            throw new InvalidArgumentException('Scoped disks need a `disk` to scope.');
        }

        if (is_string($prefix = $config['prefix'] ?? null) === false || trim($prefix, '/') === '') {
            throw new InvalidArgumentException('Scoped disks need a `prefix`.');
        }

        $adapter = $this->adapterOf($this->disk($parent)->getDriver());

        return new PathPrefixedAdapter($adapter, trim($prefix, '/'));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    protected function disksConfig(): array
    {
        $disks = $this->kirby->option('beebmx.storage.disks', []);
        $disks = is_array($disks) ? $disks : [];

        return array_filter([
            'local' => ['driver' => 'local'],
            ...$disks,
        ], 'is_array');
    }

    protected function ensurePackage(string $class, string $package, string $feature): void
    {
        if (class_exists($class) === false) {
            throw new RuntimeException('Install "'.$package.'" to use the '.$feature.': composer require '.$package);
        }
    }

    protected function adapterOf(FilesystemOperator $operator): FilesystemAdapter
    {
        if ($operator instanceof Flysystem) {
            return (fn (): FilesystemAdapter => $this->adapter)->call($operator);
        }

        throw new InvalidArgumentException('The scoped disk can only scope Flysystem disks.');
    }

    protected function realpath(string $path): string
    {
        return Path::normalize(realpath($path) ?: $path);
    }

    protected function resolve(string $name): Filesystem
    {
        return $this->createDisk($this->getConfig($name), $name);
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    protected function withDefaults(array $config): array
    {
        foreach (['root', 'url'] as $key) {
            if (($config[$key] ?? null) instanceof Closure) {
                $config[$key] = $config[$key]($this->kirby);
            }
        }

        if (($config['driver'] ?? null) === 'local') {
            $config['root'] ??= Path::base($this->kirby);
        }

        if (($config['driver'] ?? null) !== 'scoped' && is_string($config['url'] ?? null)) {
            $config['public_url'] ??= $config['url'];
        }

        return $config;
    }

    /**
     * @param  array<int, mixed>  $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->disk()->{$method}(...$parameters);
    }
}
