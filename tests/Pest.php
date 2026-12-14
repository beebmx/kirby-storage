<?php

use Beebmx\KirbyStorage\Content\FilesystemStorage;
use Beebmx\KirbyStorage\Facades\Storage;
use Beebmx\KirbyStorage\StorageManager;
use Kirby\CLI\CLI;
use Kirby\Cms\App as Kirby;
use Kirby\Filesystem\Dir;
use League\CLImate\Util\Writer\Buffer;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->beforeEach(function () {
        Storage::flush();
        StorageManager::flushDrivers();
        FilesystemStorage::flush();
        remoteAdapter(fresh: true);
    })
    ->afterEach(function () {
        Dir::remove(tmp());
    })
    ->in('Feature', 'Unit');

/*
|--------------------------------------------------------------------------
| Plugin
|--------------------------------------------------------------------------
|
| The plugin is registered like in a site, with its options, components,
| fields, hooks and commands, so every Kirby instance of the tests has it.
|
*/

require_once dirname(__DIR__).'/index.php';

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * Creates a Kirby instance with the plugin and a temporary content folder
 */
function App(array $options = [], array $site = [], array $languages = [], array $users = [], array $roots = [], array $roles = []): Kirby
{
    Kirby::$enableWhoops = false;

    $tmp = tmp(uniqid());

    $kirby = new Kirby([
        'roots' => array_merge([
            'index' => $tmp,
            'content' => $tmp.'/content',
            'media' => $tmp.'/media',
            'accounts' => $tmp.'/accounts',
            'sessions' => $tmp.'/sessions',
            'cache' => $tmp.'/cache',
            'site' => fixtures('site'),
            'license' => $tmp.'/site/config/.license',
        ], $roots),
        'urls' => [
            'index' => 'https://example.com',
        ],
        'options' => array_merge(
            $languages === [] ? [] : ['languages' => true],
            $options,
        ),
        'site' => $site === [] ? null : $site,
        'languages' => $languages,
        'users' => $users === [] ? null : $users,
        'roles' => $roles === [] ? null : $roles,
    ]);

    Storage::flush();
    FilesystemStorage::flush();

    return $kirby;
}

/**
 * Creates a Kirby instance that stores the content and files in a `memory` disk
 */
function RemoteApp(array $options = [], array $languages = [], array $users = [], string|false $url = 'https://cdn.example.com', array $roles = []): Kirby
{
    return App(
        options: array_replace_recursive([
            'beebmx.storage' => [
                'default' => 'remote',
                'disks' => [
                    'remote' => array_filter(['driver' => fn () => remoteAdapter(), 'url' => $url]),
                ],
            ],
        ], $options),
        languages: $languages,
        users: $users,
        roles: $roles,
    );
}

/**
 * The memory adapter of the `remote` disk, shared by every Kirby instance of a test
 */
function remoteAdapter(bool $fresh = false): InMemoryFilesystemAdapter
{
    static $adapter = null;

    if ($fresh || $adapter === null) {
        $adapter = new InMemoryFilesystemAdapter;
    }

    return $adapter;
}

/**
 * The files of a folder of a disk and its subfolders, without the revisions of the roots
 */
function diskFiles(?string $directory = null, string $disk = 'remote'): array
{
    return array_values(array_filter(
        Storage::disk($disk)->allFiles($directory),
        fn (string $path) => basename($path) !== '.revision'
    ));
}

/**
 * The files Kirby left in a local folder, like the content folder
 */
function localFiles(string $directory): array
{
    return is_dir($directory) ? array_values(array_filter(Dir::index($directory, true), fn (string $path) => is_file($directory.'/'.$path))) : [];
}

/**
 * Runs a command of the plugin and returns what it printed
 */
function commandOutput(string $name, string ...$args): string
{
    $command = Kirby::instance()->extensions('commands')[$name];
    $cli = new CLI;
    $climate = $cli->climate();
    $buffer = new Buffer;

    $climate->arguments->add($command['args']);
    $climate->arguments->parse(['kirby', ...$args]);
    $climate->output->add('buffer', $buffer);
    $climate->output->defaultTo('buffer');

    $command['command']($cli);

    return $buffer->get();
}

/**
 * The languages of a multi-language site
 */
function languages(): array
{
    return [
        ['code' => 'en', 'name' => 'English', 'default' => true],
        ['code' => 'es', 'name' => 'Español'],
    ];
}

function fixtures(string $path = ''): string
{
    return rtrim(dirname(__DIR__).'/tests/Fixtures/'.$path, '/');
}

/**
 * Returns a path in the temporary folder of the current process: tests that
 * run in parallel (`--parallel`) never share or delete each other's files
 */
function tmp(string $path = ''): string
{
    return rtrim(fixtures('tmp/'.getmypid().'/'.$path), '/');
}

/**
 * Writes a temporary local file and returns its path
 */
function localFile(string $name = 'file.txt', string $content = 'Hello'): string
{
    $path = tmp('files/'.uniqid().'/'.$name);
    Dir::make(dirname($path));
    file_put_contents($path, $content);

    return $path;
}
