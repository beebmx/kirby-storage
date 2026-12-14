<?php

use Beebmx\KirbyStorage\Facades\Storage;
use Beebmx\KirbyStorage\Filesystem;
use Beebmx\KirbyStorage\StorageManager;

it('passes calls to the default disk', function () {
    RemoteApp();

    Storage::put('hello.txt', 'Hello');

    expect(Storage::get('hello.txt'))->toBe('Hello')
        ->and(Storage::disk('remote')->exists('hello.txt'))->toBeTrue()
        ->and(Storage::url('hello.txt'))->toBe('https://cdn.example.com/hello.txt');
});

it('returns the disks', function () {
    RemoteApp();

    expect(Storage::disk())->toBeInstanceOf(Filesystem::class)
        ->and(Storage::disk('local')->isLocal())->toBeTrue()
        ->and(Storage::getDefaultDriver())->toBe('remote');
});

it('creates a manager for every kirby instance', function () {
    $first = Storage::manager(App());
    $second = Storage::manager(RemoteApp());

    expect($first)->not->toBe($second)
        ->and(Storage::manager())->toBe($second)
        ->and(Storage::manager()->kirby())->toBe($second->kirby());
});

it('swaps and flushes the manager', function () {
    $manager = new StorageManager(App());

    Storage::swap($manager);
    expect(Storage::manager())->toBe($manager);

    Storage::flush();
    expect(Storage::manager())->not->toBe($manager);
});

it('has a helper', function () {
    RemoteApp();

    expect(storage())->toBeInstanceOf(StorageManager::class)
        ->and(storage('remote'))->toBe(Storage::disk('remote'));
});
