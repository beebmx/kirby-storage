<?php

use Beebmx\KirbyStorage\Facades\Storage;
use Beebmx\KirbyStorage\Mirror;
use Kirby\CLI\CLI;
use Kirby\Cms\App;
use Kirby\Filesystem\Dir;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;

/**
 * Creates a site in the content folder, before the disks were set
 */
function localSite(array $languages = [], array $users = []): App
{
    $kirby = App(languages: $languages);
    $kirby->impersonate('kirby');

    foreach ($users as $user) {
        $kirby->users()->create($user);
    }

    $kirby->site()->update(['title' => 'My site']);
    $page = $kirby->site()->createChild(['slug' => 'blog', 'template' => 'default', 'content' => ['title' => 'Blog', 'text' => 'Hello']])->changeStatus('listed');
    $page->createFile(['source' => localFile('photo.jpg', 'image'), 'filename' => 'photo.jpg', 'content' => ['alt' => 'A photo']]);
    $page->createChild(['slug' => 'draft', 'template' => 'default', 'content' => ['title' => 'Draft']]);

    if ($languages !== []) {
        $kirby->page('blog')->update(['text' => 'Hola'], 'es');
    }

    return $kirby;
}

/**
 * The memory adapter of the `backup` disk, shared by every Kirby instance of a test
 */
function backupAdapter(bool $fresh = false): InMemoryFilesystemAdapter
{
    static $adapter = null;

    if ($fresh || $adapter === null) {
        $adapter = new InMemoryFilesystemAdapter;
    }

    return $adapter;
}

/**
 * Runs the sync command and returns what it printed
 */
function syncOutput(string ...$args): string
{
    return commandOutput('storage:sync', ...$args);
}

/**
 * The same site with the remote disk
 */
function remoteSite(App $local, array $options = [], array $languages = []): App
{
    $remote = RemoteApp(options: $options, languages: $languages);
    Dir::copy($local->root('content'), $remote->root('content'));

    if (is_dir($local->root('accounts'))) {
        Dir::copy($local->root('accounts'), $remote->root('accounts'));
    }

    return $remote->clone();
}

beforeEach(fn () => backupAdapter(fresh: true));

it('uploads the files of the site', function () {
    $remote = remoteSite(localSite());

    $stats = (new Mirror($remote))->sync(content: false);

    expect($stats)->toBe(['files' => 1, 'content' => 0, 'skipped' => 0])
        ->and(diskFiles())->toBe(['content/1_blog/photo.jpg']);
});

it('skips the files already in the disk', function () {
    $remote = remoteSite(localSite());
    (new Mirror($remote))->sync(content: false);

    expect((new Mirror($remote))->sync(content: false))->toBe(['files' => 0, 'content' => 0, 'skipped' => 1])
        ->and((new Mirror($remote))->sync(content: false, force: true))->toBe(['files' => 1, 'content' => 0, 'skipped' => 0]);
});

it('uploads the content of the site', function () {
    $remote = remoteSite(localSite());
    $paths = [];

    $stats = (new Mirror($remote))->sync(content: true, progress: function (string $type, string $path, bool $stored) use (&$paths) {
        $paths[] = $type.':'.$path;
    });

    expect($stats)->toBe(['files' => 1, 'content' => 4, 'skipped' => 0])
        ->and($paths)->toContain('content:content/site.txt', 'content:content/1_blog/default.txt', 'content:content/1_blog/_drafts/draft/default.txt', 'content:content/1_blog/photo.jpg.txt', 'file:content/1_blog/photo.jpg')
        ->and(Storage::disk('remote')->get('content/1_blog/default.txt'))->toContain('Text: Hello')
        ->and(file_get_contents($remote->root('content').'/1_blog/default.txt'))->toContain('Text: Hello')
        ->and($remote->clone()->page('blog')->text()->value())->toBe('Hello');
});

it('uploads the content of every language', function () {
    $remote = remoteSite(localSite(languages()), languages: languages());

    (new Mirror($remote))->sync(content: true);

    expect(Storage::disk('remote')->get('content/1_blog/default.en.txt'))->toContain('Text: Hello')
        ->and(Storage::disk('remote')->get('content/1_blog/default.es.txt'))->toContain('Text: Hola');
});

it('uploads the private roots', function () {
    $local = localSite(users: [['id' => 'john', 'email' => 'john@doe.co', 'role' => 'admin', 'password' => 'secret-password']]);
    $local->user('john@doe.co')->update(['city' => 'Monterrey']);
    $remote = remoteSite($local);

    $stats = (new Mirror($remote))->sync();

    expect($stats['files'])->toBe(3)
        ->and(diskFiles('accounts'))->toBe(['accounts/john/.htpasswd', 'accounts/john/index.php', 'accounts/john/user.txt'])
        ->and(Storage::disk('remote')->get('accounts/john/user.txt'))->toContain('City: Monterrey')
        ->and(Storage::disk('remote')->getVisibility('accounts/john/index.php'))->toBe('private');
});

it('uploads the whole folders of the users without the content option', function () {
    $local = localSite(users: [['id' => 'john', 'email' => 'john@doe.co', 'role' => 'admin', 'password' => 'secret-password']]);
    $remote = remoteSite($local);

    (new Mirror($remote))->sync();

    expect(diskFiles('accounts'))->toBe(['accounts/john/.htpasswd', 'accounts/john/index.php', 'accounts/john/user.txt'])
        ->and(Storage::disk('remote')->get('accounts/john/user.txt'))->toBe('');
});

it('uploads the empty content files', function () {
    $local = localSite(users: [['id' => 'john', 'email' => 'john@doe.co', 'role' => 'admin', 'password' => 'secret-password']]);
    $local->site()->createChild(['slug' => 'empty', 'template' => 'default'])->changeStatus('unlisted');
    $remote = remoteSite($local);

    (new Mirror($remote))->sync(content: true);

    expect(Storage::disk('remote')->get('accounts/john/user.txt'))->toBe('')
        ->and(Storage::disk('remote')->get('content/empty/default.txt'))->toContain('Uuid:')
        ->and($remote->clone()->page('empty'))->not->toBeNull()
        ->and($remote->clone()->user('john@doe.co'))->not->toBeNull();
});

it('uploads the sessions', function () {
    $local = localSite();
    $remote = remoteSite($local);
    Dir::make($remote->root('sessions'));
    file_put_contents($remote->root('sessions').'/session.sess', 'session');

    (new Mirror($remote))->sync();

    expect(Storage::disk('remote')->get('sessions/session.sess'))->toBe('session')
        ->and(Storage::disk('remote')->getVisibility('sessions/session.sess'))->toBe('private');
});

it('does nothing when everything stays in the content folder', function () {
    expect((new Mirror(localSite()))->sync(content: true))->toBe(['files' => 0, 'content' => 0, 'skipped' => 0]);
});

describe('from and to', function () {
    $john = ['id' => 'john', 'email' => 'john@doe.co', 'role' => 'admin', 'password' => 'secret-password'];
    $backup = fn () => ['beebmx.storage' => ['disks' => ['backup' => ['driver' => fn () => backupAdapter()]]]];

    it('copies a root back to Kirby\'s folder after it left its disk', function () use ($john) {
        (new Mirror(remoteSite(localSite(users: [$john]))))->sync();

        $kirby = RemoteApp(options: ['beebmx.storage' => ['private' => ['disk' => false]]]);
        $stats = (new Mirror($kirby))->sync(from: 'remote');

        expect($stats)->toBe(['files' => 2, 'content' => 1, 'skipped' => 0])
            ->and(localFiles($kirby->root('accounts')))->toBe(['john/.htpasswd', 'john/index.php', 'john/user.txt'])
            ->and(localFiles($kirby->root('content')))->toBe([])
            ->and($kirby->clone()->user('john@doe.co')->validatePassword('secret-password'))->toBeTrue();
    });

    it('copies the roots to the disk they moved to', function () use ($john, $backup) {
        (new Mirror(remoteSite(localSite(users: [$john]))))->sync();

        $kirby = RemoteApp(options: [...$backup(), 'beebmx.storage' => [...$backup()['beebmx.storage'], 'default' => 'backup']]);
        (new Mirror($kirby))->sync(from: 'remote');

        expect(diskFiles(disk: 'backup'))->toBe(diskFiles())
            ->and(Storage::disk('backup')->getVisibility('content/1_blog/_drafts/draft/default.txt'))->toBe('private')
            ->and(Storage::disk('backup')->getVisibility('accounts/john/.htpasswd'))->toBe('private')
            ->and(Storage::disk('backup')->getVisibility('content/1_blog/photo.jpg'))->toBe('public')
            ->and(Storage::disk('backup')->getVisibility('content/1_blog/photo.jpg.txt'))->toBe('private')
            ->and(Storage::disk('backup')->getVisibility('content/1_blog/default.txt'))->toBe('private')
            ->and($kirby->clone()->page('blog')->file('photo.jpg'))->not->toBeNull()
            ->and($kirby->clone()->user('john@doe.co'))->not->toBeNull();
    });

    it('copies Kirby\'s folders to another disk', function () use ($john, $backup) {
        $remote = remoteSite(localSite(users: [$john]), options: $backup());

        (new Mirror($remote))->sync(to: 'backup');

        expect(diskFiles(disk: 'backup'))->toContain('content/1_blog/photo.jpg', 'content/1_blog/default.txt', 'accounts/john/user.txt')
            ->and(diskFiles())->toBe([]);
    });

    it('copies a disk to Kirby\'s folders with the local disk', function () use ($john) {
        (new Mirror(remoteSite(localSite(users: [$john]))))->sync();

        $kirby = RemoteApp();
        (new Mirror($kirby))->sync(from: 'remote', to: 'local', files: false);

        expect(localFiles($kirby->root('content')))->toContain('1_blog/default.txt', 'site.txt')
            ->and(localFiles($kirby->root('content')))->not->toContain('1_blog/photo.jpg')
            ->and(localFiles($kirby->root('accounts')))->toBe(['john/user.txt']);
    });

    it('skips the roots already there', function () {
        (new Mirror(remoteSite(localSite())))->sync();

        expect((new Mirror(RemoteApp()))->sync(from: 'remote'))->toBe(['files' => 0, 'content' => 0, 'skipped' => 0]);
    });

    it('skips the files Kirby ignores', function () {
        $local = localSite();
        file_put_contents($local->root('content').'/.DS_Store', 'finder');
        file_put_contents($local->root('content').'/1_blog/.gitignore', '*');
        $remote = remoteSite($local);
        (new Mirror($remote))->sync();
        (new Mirror($remote))->sync(to: 'remote', from: 'local');

        Storage::disk('remote')->put('content/1_blog/.DS_Store', 'finder');
        $kirby = RemoteApp();
        (new Mirror($kirby))->sync(from: 'remote', to: 'local');

        expect(diskFiles())->not->toContain('content/.DS_Store', 'content/1_blog/.gitignore')
            ->and(localFiles($kirby->root('content')))->toContain('1_blog/default.txt')
            ->and(localFiles($kirby->root('content')))->not->toContain('1_blog/.DS_Store');
    });

    it('copies from and to the disks of the config by default', function () use ($john) {
        (new Mirror(remoteSite(localSite(users: [$john]))))->sync();
        $kirby = RemoteApp(options: ['beebmx.storage' => ['private' => ['disk' => false], 'sync' => ['from' => 'remote']]]);

        expect(syncOutput())->toContain('Accounts: "remote" disk → Kirby\'s folder (accounts)')
            ->and(localFiles($kirby->root('accounts')))->toBe(['john/.htpasswd', 'john/index.php', 'john/user.txt']);
    });

    it('changes the defaults of the config with the options', function () {
        remoteSite(localSite(), options: ['beebmx.storage' => ['sync' => ['from' => 'remote']]]);

        expect(syncOutput())->toContain('Nothing to sync: every root is already there.');

        $output = syncOutput('--from=local');

        expect($output)->toContain('Content: Kirby\'s folder → "remote" disk (content)')
            ->and(diskFiles())->toContain('content/1_blog/photo.jpg', 'content/1_blog/default.txt');
    });

    it('tells where every root is copied', function () use ($john) {
        (new Mirror(remoteSite(localSite(users: [$john]))))->sync();
        RemoteApp(options: ['beebmx.storage' => ['private' => ['disk' => false]]]);

        $output = syncOutput('--from=remote');

        expect($output)->toContain('Accounts: "remote" disk → Kirby\'s folder (accounts)')
            ->and($output)->not->toContain('Content:')
            ->and($output)->toContain('Synced 2 files and 1 content file.');
    });

    it('tells when it copies from and to the same disk', function () {
        RemoteApp();

        expect(syncOutput('--from=remote', '--to=remote'))->toContain('Nothing to sync: --from and --to are the same disk ("remote").')
            ->and(fn () => (new Mirror(App::instance()))->sync(from: 'remote', to: 'remote'))->toThrow(InvalidArgumentException::class);
    });

    it('never copies the failed logins of the accounts', function () use ($john) {
        $local = localSite(users: [$john]);
        file_put_contents($local->root('accounts').'/.logins', '{}');
        $remote = remoteSite($local);

        (new Mirror($remote))->sync();
        (new Mirror($remote))->sync(from: 'local', to: 'remote', force: true);
        expect(Storage::disk('remote')->fileMissing('accounts/.logins'))->toBeTrue();

        Storage::disk('remote')->put('accounts/.logins', '{}');
        $kirby = RemoteApp();
        (new Mirror($kirby))->sync(from: 'remote', to: 'local');

        expect(localFiles($kirby->root('accounts')))->not->toContain('.logins')
            ->and(localFiles($kirby->root('accounts')))->toContain('john/.htpasswd');
    });

    it('tells when a disk is not configured', function () {
        RemoteApp();

        expect(syncOutput('--from=nowhere'))->toContain('The disk "nowhere" is not configured.');
    });
});

describe('command', function () {
    it('registers the sync command', function () {
        App();

        expect((new CLI)->commands()['plugins'])->toContain('storage:sync');
    });

    it('syncs the files and the content of the site', function () {
        remoteSite(localSite());

        $output = syncOutput();

        expect(diskFiles())->toContain('content/1_blog/photo.jpg', 'content/1_blog/default.txt')
            ->and($output)->toContain('Synced 1 file and');
    });

    it('syncs only the files', function () {
        remoteSite(localSite());

        syncOutput('--files');

        expect(diskFiles())->toContain('content/1_blog/photo.jpg')
            ->and(diskFiles())->not->toContain('content/1_blog/default.txt');
    });

    it('syncs only the content', function () {
        remoteSite(localSite());

        syncOutput('--content');

        expect(diskFiles())->toContain('content/1_blog/default.txt')
            ->and(diskFiles())->not->toContain('content/1_blog/photo.jpg');
    });

    it('syncs both with both options', function () {
        remoteSite(localSite());

        syncOutput('--files', '--content');

        expect(diskFiles())->toContain('content/1_blog/photo.jpg', 'content/1_blog/default.txt');
    });

    it('tells when everything is already there', function () {
        remoteSite(localSite());

        syncOutput();
        $output = syncOutput();

        expect($output)->toContain('Nothing to sync: 5 files are already there.');
    });

    it('tells when there are no files to upload', function () {
        $local = localSite();
        $local->page('blog')->file('photo.jpg')->delete();
        remoteSite($local);

        $output = syncOutput('--files');

        expect($output)->toContain('Nothing to sync: there are no files to copy.');
    });
});
