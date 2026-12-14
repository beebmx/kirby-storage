<?php

use Beebmx\KirbyStorage\Facades\Storage;
use Kirby\CLI\CLI;

/**
 * Runs the refresh command and returns what it printed
 */
function refreshOutput(): string
{
    return commandOutput('storage:refresh');
}

it('registers the refresh command', function () {
    App();

    expect((new CLI)->commands()['plugins'])->toContain('storage:refresh');
});

it('replaces the revision of the content and the accounts', function () {
    $kirby = RemoteApp();
    $kirby->impersonate('kirby');
    $kirby->site()->update(['title' => 'My site']);

    $content = Storage::disk('remote')->get('content/.revision');
    $accounts = Storage::disk('remote')->get('accounts/.revision');

    $output = refreshOutput();

    expect(Storage::disk('remote')->get('content/.revision'))->not->toBeNull()->not->toBe($content)
        ->and(Storage::disk('remote')->get('accounts/.revision'))->not->toBeNull()->not->toBe($accounts)
        ->and(Storage::disk('remote')->getVisibility('content/.revision'))->toBe('private')
        ->and($output)->toContain('Content: "remote" disk (content)', 'Accounts: "remote" disk (accounts)', 'Refreshed 2 roots');
});

it('finds the changes made in the disk without Kirby', function () {
    $kirby = RemoteApp();
    $kirby->impersonate('kirby');
    $kirby->site()->createChild(['slug' => 'blog', 'template' => 'default', 'content' => ['title' => 'Blog']])->changeStatus('listed');

    Storage::disk('remote')->put('content/2_news/default.txt', 'Title: News');

    expect($kirby->clone()->page('news'))->toBeNull();

    refreshOutput();

    expect($kirby->clone()->page('news')?->title()->value())->toBe('News');
});

it('only refreshes the roots kept in the disks', function () {
    RemoteApp(options: ['beebmx.storage' => ['private' => ['disk' => false]]]);

    $output = refreshOutput();

    expect($output)->toContain('Content: "remote" disk', 'Refreshed 1 root')
        ->and($output)->not->toContain('Accounts:')
        ->and(Storage::disk('remote')->fileExists('accounts/.revision'))->toBeFalse();
});

it('tells when Kirby keeps the content and the accounts', function () {
    App();

    expect(refreshOutput())->toContain('Nothing to refresh');
});

it('tells when a disk is read-only', function () {
    RemoteApp(options: ['beebmx.storage' => ['disks' => ['remote' => ['read-only' => true]]]]);

    $output = refreshOutput();

    expect($output)->toContain('can\'t be refreshed')
        ->and($output)->not->toContain('Refreshed');
});
