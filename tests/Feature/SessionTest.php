<?php

use Beebmx\KirbyStorage\Facades\Storage;
use Beebmx\KirbyStorage\Session\FilesystemStore;
use Kirby\Exception\LogicException;
use Kirby\Session\FileStore;

beforeEach(fn () => remoteAdapter(fresh: true));

it('stores the sessions in the private disk', function () {
    $kirby = RemoteApp();
    $session = $kirby->sessions()->create(['mode' => 'manual']);
    $session->set('user', 'john');
    $session->commit();

    $files = diskFiles('sessions');

    expect($kirby->sessions()->store())->toBeInstanceOf(FilesystemStore::class)
        ->and($files)->toHaveCount(1)
        ->and($files[0])->toMatch('/^sessions\/[0-9]+\.[a-z0-9]+\.sess$/')
        ->and(Storage::disk('remote')->getVisibility($files[0]))->toBe('private')
        ->and(is_dir($kirby->root('sessions')))->toBeFalse();
});

it('reads the sessions from the private disk', function () {
    $session = RemoteApp()->sessions()->create(['mode' => 'manual']);
    $session->set('user', 'john');
    $session->commit();

    // another server, or the same one after a deploy
    $kirby = RemoteApp();

    expect($kirby->sessions()->getManually($session->token())->get('user'))->toBe('john');
});

it('deletes the sessions from the private disk', function () {
    $session = RemoteApp()->sessions()->create(['mode' => 'manual']);
    $session->commit();
    $session->destroy();

    expect(diskFiles('sessions'))->toBe([]);
});

it('deletes the expired sessions from the private disk', function () {
    $kirby = RemoteApp();
    $active = 'sessions/'.(time() + 3600).'.def456.sess';
    Storage::disk('remote')->put('sessions/1000.abc123.sess', 'expired');
    Storage::disk('remote')->put($active, 'active');
    Storage::disk('remote')->put('sessions/.gitignore', '*');

    $kirby->sessions()->store()->collectGarbage();

    expect(diskFiles('sessions'))->toBe(['sessions/.gitignore', $active]);
});

it('only writes the sessions it locked', function () {
    RemoteApp()->sessions()->store()->set(time() + 3600, 'abc123', 'data');
})->throws(LogicException::class);

it('keeps the sessions in the sessions folder of Kirby', function () {
    $kirby = RemoteApp(options: ['beebmx.storage' => ['private' => ['disk' => false]]]);

    expect($kirby->sessions()->store())->toBeInstanceOf(FileStore::class);
});
