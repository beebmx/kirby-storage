<?php

use Beebmx\KirbyStorage\Cms\License;
use Beebmx\KirbyStorage\Cms\System;
use Beebmx\KirbyStorage\Facades\Storage;
use Beebmx\KirbyStorage\Mirror;
use Kirby\Cms\System as KirbySystem;
use Kirby\Data\Json;

beforeEach(fn () => remoteAdapter(fresh: true));

it('reads the license from the private disk', function () {
    $kirby = RemoteApp();
    Storage::disk('remote')->put('site/config/.license', Json::encode(['code' => 'FREE', 'email' => 'john@doe.co']));

    expect($kirby->system()->license())->toBeInstanceOf(License::class)
        ->and($kirby->system()->license()->email())->toBe('john@doe.co')
        ->and(file_exists($kirby->root('license')))->toBeFalse();
});

it('returns a missing license when the disk has none', function () {
    expect(RemoteApp()->system()->license()->status()->value())->toBe('missing');
});

it('stores the license in the private disk', function () {
    $kirby = RemoteApp(options: ['url' => 'http://localhost']);

    expect($kirby->system()->register('FREE', 'john@doe.co'))->toBeTrue()
        ->and($kirby->system()->license()->status()->value())->toBe('acknowledged');

    expect(Json::decode(Storage::disk('remote')->get('site/config/.license')))->toMatchArray(['code' => 'FREE', 'email' => 'john@doe.co'])
        ->and(Storage::disk('remote')->getVisibility('site/config/.license'))->toBe('private')
        ->and(file_exists($kirby->root('license')))->toBeFalse()
        ->and($kirby->clone()->system()->license()->email())->toBe('john@doe.co');
});

it('deletes the license from the private disk', function () {
    $kirby = RemoteApp();
    Storage::disk('remote')->put('site/config/.license', Json::encode(['code' => 'FREE', 'email' => 'john@doe.co']));

    expect($kirby->system()->license()->delete())->toBeTrue()
        ->and(Storage::disk('remote')->exists('site/config/.license'))->toBeFalse();
});

it('keeps the license in the config folder of Kirby', function () {
    $kirby = RemoteApp(options: ['beebmx.storage' => ['private' => ['disk' => false]]]);

    expect($kirby->system())->not->toBeInstanceOf(System::class)
        ->and($kirby->system())->toBeInstanceOf(KirbySystem::class);
});

it('uploads and downloads the license with the sync', function () {
    $kirby = RemoteApp();
    $root = $kirby->root('license');
    mkdir(dirname($root), recursive: true);
    file_put_contents($root, Json::encode(['code' => 'FREE', 'email' => 'john@doe.co']));

    (new Mirror($kirby))->sync();

    expect(Storage::disk('remote')->get('site/config/.license'))->toContain('john@doe.co')
        ->and(Storage::disk('remote')->getVisibility('site/config/.license'))->toBe('private')
        ->and(Storage::disk('remote')->exists('site/config/.license/.revision'))->toBeFalse();

    unlink($root);

    $local = RemoteApp(options: ['beebmx.storage' => ['private' => ['disk' => false]]]);
    (new Mirror($local))->sync(from: 'remote');

    expect(file_get_contents($local->root('license')))->toContain('john@doe.co');
});
