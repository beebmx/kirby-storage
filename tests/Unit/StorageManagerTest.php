<?php

use Beebmx\KirbyStorage\Facades\Storage;
use Beebmx\KirbyStorage\Filesystem;
use Beebmx\KirbyStorage\StorageManager;
use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\UnableToWriteFile;

describe('disks', function () {
    it('uses the folder of the project as the default local disk', function () {
        $kirby = App();
        $manager = new StorageManager($kirby);

        expect($manager->getDefaultDriver())->toBe('local')
            ->and($manager->disk()->name())->toBe('local')
            ->and($manager->disk()->isLocal())->toBeTrue()
            ->and($manager->disk()->config('root'))->toBe($kirby->root('index'))
            ->and($manager->isKirbyRoot(null, 'content'))->toBeTrue()
            ->and($manager->isKirbyRoot(null, 'accounts'))->toBeTrue();
    });

    it('uses the base root as the folder of the project', function () {
        $kirby = App(roots: [
            'index' => tmp('project/public'),
            'base' => $base = tmp('project'),
            'content' => $base.'/content',
            'accounts' => $base.'/storage/accounts',
        ]);
        $manager = new StorageManager($kirby);

        expect($manager->disk()->config('root'))->toBe($base)
            ->and($manager->isKirbyRoot(null, 'content'))->toBeTrue()
            ->and($manager->isKirbyRoot(null, 'accounts'))->toBeTrue();
    });

    it('checks if a local disk is not the folder of a root of kirby', function () {
        $manager = new StorageManager(App(options: [
            'beebmx.storage.disks' => ['other' => ['driver' => 'local', 'root' => tmp('other')]],
        ]));

        expect($manager->isKirbyRoot('other', 'content'))->toBeFalse()
            ->and($manager->kirbyDisk()->isLocal())->toBeTrue()
            ->and($manager->isKirbyRoot($manager->kirbyDisk(), 'content'))->toBeTrue();
    });

    it('checks the prefix with the folder of the roots of kirby', function () {
        $manager = new StorageManager(App(options: ['beebmx.storage.prefix' => 'storage.test']));

        expect($manager->isKirbyRoot(null, 'content'))->toBeFalse();
    });

    it('always has a local disk', function () {
        $manager = new StorageManager(App(options: ['beebmx.storage.disks' => ['remote' => ['driver' => 'memory']]]));

        expect($manager->names())->toBe(['local', 'remote'])
            ->and($manager->has('local'))->toBeTrue()
            ->and($manager->has('remote'))->toBeTrue()
            ->and($manager->has('missing'))->toBeFalse();
    });

    it('uses the default disk of the options', function () {
        $manager = new StorageManager(RemoteApp());

        expect($manager->getDefaultDriver())->toBe('remote')
            ->and($manager->disk()->isLocal())->toBeFalse()
            ->and($manager->isKirbyRoot(null, 'content'))->toBeFalse();
    });

    it('keeps the disks once they are created', function () {
        $manager = new StorageManager(RemoteApp());

        expect($manager->disk('remote'))->toBe($manager->disk('remote'))
            ->and($manager->drive('remote'))->toBe($manager->disk())
            ->and($manager->forgetDisk('remote')->disk('remote'))->not->toBe($manager->disk('local'));
    });

    it('forgets all the disks', function () {
        $manager = new StorageManager(RemoteApp());
        $disk = $manager->disk();

        expect($manager->forgetDisk()->disk())->not->toBe($disk);
    });

    it('throws for disks that are not configured', function () {
        (new StorageManager(App()))->disk('missing');
    })->throws(InvalidArgumentException::class, 'The disk "missing" is not configured.');

    it('throws for drivers that are not supported', function () {
        (new StorageManager(App(options: ['beebmx.storage.disks' => ['dropbox' => ['driver' => 'dropbox']]])))->disk('dropbox');
    })->throws(InvalidArgumentException::class, 'The driver "dropbox" of the disk "dropbox" is not supported.');

    it('explains which package is missing for a driver', function () {
        $manager = new StorageManager(App());

        (fn () => $this->ensurePackage('Missing\\Adapter', 'league/flysystem-aws-s3-v3', 's3 driver'))->call($manager);
    })->throws(RuntimeException::class, 'Install "league/flysystem-aws-s3-v3" to use the s3 driver');

    it('resolves roots and urls from closures', function () {
        $kirby = App(options: ['beebmx.storage.disks' => ['public' => [
            'driver' => 'local',
            'root' => fn ($kirby) => $kirby->root('index').'/storage',
            'url' => fn ($kirby) => $kirby->url('index').'/storage',
        ]]]);

        $disk = (new StorageManager($kirby))->disk('public');
        $disk->put('photo.jpg', 'image');

        expect($disk->config('root'))->toBe($kirby->root('index').'/storage')
            ->and(file_exists($kirby->root('index').'/storage/photo.jpg'))->toBeTrue()
            ->and($disk->url('photo.jpg'))->toBe('https://example.com/storage/photo.jpg');
    });

    it('sets disks', function () {
        $manager = new StorageManager(App());
        $manager->set('custom', new Flysystem(new InMemoryFilesystemAdapter));
        $manager->disk('custom')->put('a.txt', 'a');

        expect($manager->disk('custom'))->toBeInstanceOf(Filesystem::class)
            ->and($manager->disk('custom')->get('a.txt'))->toBe('a');
    });

    it('passes calls to the default disk', function () {
        $manager = new StorageManager(RemoteApp());
        $manager->put('hello.txt', 'Hello');

        expect($manager->disk('remote')->get('hello.txt'))->toBe('Hello');
    });
});

describe('drivers', function () {
    it('builds disks on demand', function () {
        $manager = new StorageManager(App());

        expect($manager->build(['driver' => 'memory'])->driverName())->toBe('memory')
            ->and($manager->build(tmp('ondemand'))->isLocal())->toBeTrue()
            ->and($manager->build(['driver' => 'memory'])->name())->toBe('ondemand');
    });

    it('registers custom drivers', function () {
        $manager = new StorageManager(App(options: ['beebmx.storage.disks' => ['custom' => ['driver' => 'custom', 'url' => 'https://custom.com']]]));
        $manager->extend('custom', fn (array $config) => new InMemoryFilesystemAdapter);

        $disk = $manager->disk('custom');
        $disk->put('a.txt', 'a');

        expect($disk->get('a.txt'))->toBe('a')
            ->and($disk->url('a.txt'))->toBe('https://custom.com/a.txt');
    });

    it('accepts closures as drivers', function () {
        $manager = new StorageManager(App(options: ['beebmx.storage.disks' => [
            'closure' => ['driver' => fn (array $config) => new Flysystem(new InMemoryFilesystemAdapter)],
        ]]));

        expect($manager->disk('closure')->put('a.txt', 'a'))->toBeTrue();
    });

    it('throws when a custom driver returns something else', function () {
        $manager = new StorageManager(App());
        $manager->extend('wrong', fn () => 'nothing');

        $manager->build(['driver' => 'wrong']);
    })->throws(InvalidArgumentException::class, 'must return a Flysystem adapter');

    it('scopes a disk to a folder of another disk', function () {
        $manager = new StorageManager(App(options: ['beebmx.storage.disks' => [
            'remote' => ['driver' => 'memory'],
            'avatars' => ['driver' => 'scoped', 'disk' => 'remote', 'prefix' => 'users/avatars', 'url' => 'https://cdn.example.com/avatars'],
        ]]));

        $manager->disk('avatars')->put('john.jpg', 'image');

        expect($manager->disk('remote')->get('users/avatars/john.jpg'))->toBe('image')
            ->and($manager->disk('avatars')->url('john.jpg'))->toBe('https://cdn.example.com/avatars/john.jpg');
    });

    it('needs a disk and a prefix for scoped disks', function (array $config, string $message) {
        (new StorageManager(App(options: ['beebmx.storage.disks' => ['remote' => ['driver' => 'memory']]])))->build(['driver' => 'scoped', ...$config]);
    })->with([
        'without disk' => [['prefix' => 'avatars'], 'Scoped disks need a `disk` to scope.'],
        'without prefix' => [['disk' => 'remote'], 'Scoped disks need a `prefix`.'],
    ])->throws(InvalidArgumentException::class);

    it('prefixes the paths of a disk', function () {
        $root = tmp('prefixed');
        $disk = (new StorageManager(App()))->build(['driver' => 'local', 'root' => $root, 'prefix' => 'uploads']);

        $disk->put('a.txt', 'a');

        expect(file_exists($root.'/uploads/a.txt'))->toBeTrue()
            ->and($disk->files())->toBe(['a.txt']);
    });

    it('creates read-only disks', function () {
        $disk = (new StorageManager(App()))->build(['driver' => 'memory', 'read-only' => true, 'throw' => true]);

        $disk->put('a.txt', 'a');
    })->throws(UnableToWriteFile::class);
});

describe('testing', function () {
    it('fakes a disk', function () {
        $kirby = RemoteApp();
        $disk = Storage::fake('remote');

        Storage::disk('remote')->put('a.txt', 'a');

        expect($disk->isLocal())->toBeTrue()
            ->and($disk->path())->toBe($kirby->root('cache').'/beebmx-storage/testing/remote')
            ->and(file_exists($disk->path('a.txt')))->toBeTrue();

        $disk->assertExists('a.txt', 'a');
    });

    it('starts every fake empty', function () {
        RemoteApp();
        Storage::fake('remote')->put('a.txt', 'a');

        Storage::fake('remote')->assertMissing('a.txt');
    });

    it('keeps the files of persistent fakes', function () {
        RemoteApp();
        Storage::persistentFake('remote')->put('a.txt', 'a');

        Storage::forgetDisk('remote');

        Storage::persistentFake('remote')->assertExists('a.txt');
    });
});
