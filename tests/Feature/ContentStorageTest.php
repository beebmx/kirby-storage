<?php

use Beebmx\KirbyStorage\Content\FilesystemStorage;
use Beebmx\KirbyStorage\Facades\Storage;
use Kirby\Cms\App;
use Kirby\Cms\Language;
use Kirby\Content\PlainTextStorage;
use Kirby\Content\VersionId;
use Kirby\Filesystem\Dir;

function createPage(array $content = ['title' => 'Blog', 'text' => 'Hello'], string $slug = 'blog')
{
    $kirby = App::instance();
    $kirby->impersonate('kirby');

    return $kirby->site()->createChild(['slug' => $slug, 'template' => 'default', 'content' => $content])->changeStatus('listed');
}

describe('local', function () {
    it('keeps the content in the content folder by default', function () {
        App();
        $page = createPage();

        expect($page->storage())->toBeInstanceOf(PlainTextStorage::class)
            ->and($page->storage())->not->toBeInstanceOf(FilesystemStorage::class)
            ->and(file_get_contents($page->root().'/default.txt'))->toContain('Text: Hello');
    });

    it('keeps the content in the content folder when it is disabled', function () {
        RemoteApp(options: ['beebmx.storage' => ['content' => false]]);
        $page = createPage();

        expect($page->storage())->not->toBeInstanceOf(FilesystemStorage::class)
            ->and(Storage::disk('remote')->exists('content/1_blog/default.txt'))->toBeFalse();
    });

    it('keeps the content in the content folder with a disk of the content folder', function () {
        RemoteApp(options: ['beebmx.storage' => ['content' => 'local']]);

        expect(createPage()->storage())->not->toBeInstanceOf(FilesystemStorage::class);
    });
});

describe('disk', function () {
    it('stores the content in the default disk', function () {
        RemoteApp();
        $page = createPage();

        expect($page->storage())->toBeInstanceOf(FilesystemStorage::class)
            ->and(Storage::disk('remote')->get('content/1_blog/default.txt'))->toContain('Title: Blog')->toContain('Text: Hello');
    });

    it('stores the content in its own disk', function () {
        App(options: ['beebmx.storage' => [
            'content' => 'content',
            'disks' => ['content' => ['driver' => 'memory']],
        ]]);

        createPage();

        expect(Storage::disk('content')->get('content/1_blog/default.txt'))->toContain('Text: Hello');
    });

    it('keeps nothing in the content folder', function () {
        $kirby = RemoteApp();
        $page = createPage();

        expect(is_dir($page->root()))->toBeFalse()
            ->and(localFiles($kirby->root('content')))->toBe([]);
    });

    it('reads the content from the disk', function () {
        $kirby = RemoteApp();
        createPage();

        Storage::disk('remote')->put('content/1_blog/default.txt', "Title: Blog\n\n----\n\nText: From the disk");
        FilesystemStorage::flush();

        $page = $kirby->clone()->page('blog');

        expect($page->text()->value())->toBe('From the disk')
            ->and($page->intendedTemplate()->name())->toBe('default')
            ->and($page->isListed())->toBeTrue();
    });

    it('updates the content in the disk', function () {
        RemoteApp();

        $page = createPage()->update(['text' => 'Updated']);

        expect($page->text()->value())->toBe('Updated')
            ->and(Storage::disk('remote')->get('content/1_blog/default.txt'))->toContain('Text: Updated')
            ->and(file_exists($page->root().'/default.txt'))->toBeFalse();
    });

    it('stores the changes of a page in the disk', function () {
        RemoteApp();
        $page = createPage();

        $page->version('changes')->save(['text' => 'Draft text']);

        expect(Storage::disk('remote')->get('content/1_blog/_changes/default.txt'))->toContain('Text: Draft text')
            ->and($page->version('changes')->content()->get('text')->value())->toBe('Draft text')
            ->and($page->version('latest')->content()->get('text')->value())->toBe('Hello');
    });

    it('stores the content of the site', function () {
        $kirby = RemoteApp();
        $kirby->impersonate('kirby');

        $kirby->site()->update(['title' => 'My site']);

        expect(Storage::disk('remote')->get('content/site.txt'))->toContain('Title: My site')
            ->and($kirby->site()->title()->value())->toBe('My site');
    });

    it('stores the content of the files', function () {
        RemoteApp();
        $page = createPage();

        $file = $page->createFile(['source' => localFile('photo.jpg'), 'filename' => 'photo.jpg', 'content' => ['alt' => 'A photo']]);

        expect(Storage::disk('remote')->get('content/1_blog/photo.jpg.txt'))->toContain('Alt: A photo')
            ->and(file_exists($file->root().'.txt'))->toBeFalse()
            ->and($file->alt()->value())->toBe('A photo');
    });

    it('stores the content of the users', function () {
        $kirby = RemoteApp(users: [['id' => 'john', 'email' => 'john@doe.co', 'role' => 'admin']]);
        $kirby->impersonate('kirby');

        $kirby->user('john@doe.co')->update(['city' => 'Monterrey']);

        expect(Storage::disk('remote')->get('accounts/john/user.txt'))->toContain('City: Monterrey');
    });

    it('stores the content of drafts in the drafts folder', function () {
        $kirby = RemoteApp();
        $kirby->impersonate('kirby');

        $draft = $kirby->site()->createChild(['slug' => 'draft', 'template' => 'default', 'content' => ['title' => 'Draft']]);

        expect($draft->isDraft())->toBeTrue()
            ->and(Storage::disk('remote')->get('content/_drafts/draft/default.txt'))->toContain('Title: Draft');

        $draft->changeStatus('listed');

        expect(Storage::disk('remote')->exists('content/_drafts/draft/default.txt'))->toBeFalse()
            ->and(Storage::disk('remote')->get('content/1_draft/default.txt'))->toContain('Title: Draft');
    });

    it('never reads the content folder', function () {
        $kirby = App();
        createPage(['title' => 'Blog', 'text' => 'Only in the content folder']);

        $remote = RemoteApp(options: ['beebmx.storage.content' => 'remote']);
        Dir::copy($kirby->root('content'), $remote->root('content'));

        expect($remote->page('blog'))->toBeNull()
            ->and($remote->site()->children()->count())->toBe(0);
    });

    it('deletes the content from the disk', function () {
        RemoteApp();
        $page = createPage();
        $storage = $page->storage();

        $storage->delete(VersionId::latest(), Language::single());

        expect(Storage::disk('remote')->exists('content/1_blog/default.txt'))->toBeFalse()
            ->and($storage->exists(VersionId::latest(), Language::single()))->toBeFalse();
    });

    it('returns the modification date of the disk', function () {
        RemoteApp();
        $storage = createPage()->storage();

        expect($storage->modified(VersionId::latest(), Language::single()))->toBe(Storage::disk('remote')->lastModified('content/1_blog/default.txt'))
            ->and($storage->modified(VersionId::changes(), Language::single()))->toBeNull();
    });

    it('touches the content of the disk', function () {
        RemoteApp();
        $storage = createPage()->storage();

        $storage->touch(VersionId::latest(), Language::single());

        expect(Storage::disk('remote')->get('content/1_blog/default.txt'))->toContain('Text: Hello');
    });

    it('caches the content of the disk', function () {
        $kirby = RemoteApp(options: ['beebmx.storage' => ['cache' => ['content' => true]]]);
        createPage()->update(['text' => 'Hello']);

        expect($kirby->cache('beebmx.storage.content')->get('remote/content/1_blog/default.txt')['fields'])->toMatchArray(['title' => 'Blog', 'text' => 'Hello']);
    });

    it('compares storage locations by their disk path', function () {
        RemoteApp();
        $page = createPage();
        $storage = new FilesystemStorage($page);

        expect($storage->isSameStorageLocation(VersionId::latest(), Language::single(), toStorage: new FilesystemStorage($page)))->toBeTrue()
            ->and($storage->isSameStorageLocation(VersionId::latest(), Language::single(), VersionId::changes()))->toBeFalse()
            ->and($storage->isSameStorageLocation(VersionId::latest(), Language::single(), toStorage: new PlainTextStorage($page)))->toBeFalse();
    });
});

describe('languages', function () {
    it('stores the content of every language', function () {
        $kirby = RemoteApp(languages: languages());
        $kirby->impersonate('kirby');

        $page = $kirby->site()->createChild(['slug' => 'blog', 'template' => 'default', 'content' => ['title' => 'Blog', 'text' => 'Hello']]);
        $page->update(['text' => 'Hola'], 'es');

        expect(Storage::disk('remote')->get('content/_drafts/blog/default.en.txt'))->toContain('Text: Hello')
            ->and(Storage::disk('remote')->get('content/_drafts/blog/default.es.txt'))->toContain('Text: Hola')
            ->and(file_exists($page->root().'/default.en.txt'))->toBeFalse()
            ->and(file_exists($page->root().'/default.es.txt'))->toBeFalse();
    });

    it('reads the content of every language', function () {
        $kirby = RemoteApp(languages: languages());
        $kirby->impersonate('kirby');

        $kirby->site()->createChild(['slug' => 'blog', 'template' => 'default', 'content' => ['title' => 'Blog', 'text' => 'Hello']])
            ->update(['title' => 'Blog', 'text' => 'Hola'], 'es');

        $page = $kirby->clone()->page('blog');

        expect($page->content('en')->get('text')->value())->toBe('Hello')
            ->and($page->content('es')->get('text')->value())->toBe('Hola')
            ->and($page->translation('es')->exists())->toBeTrue();
    });

    it('stores the content of the files in every language', function () {
        $kirby = RemoteApp(languages: languages());
        $kirby->impersonate('kirby');

        $page = $kirby->site()->createChild(['slug' => 'blog', 'template' => 'default']);
        $file = $page->createFile(['source' => localFile('photo.jpg'), 'filename' => 'photo.jpg', 'content' => ['alt' => 'A photo']]);
        $file->update(['alt' => 'Una foto'], 'es');

        expect(Storage::disk('remote')->get('content/_drafts/blog/photo.jpg.en.txt'))->toContain('Alt: A photo')
            ->and(Storage::disk('remote')->get('content/_drafts/blog/photo.jpg.es.txt'))->toContain('Alt: Una foto');
    });

    it('stores the changes of every language', function () {
        $kirby = RemoteApp(languages: languages());
        $kirby->impersonate('kirby');

        $page = $kirby->site()->createChild(['slug' => 'blog', 'template' => 'default', 'content' => ['title' => 'Blog']]);
        $page->version('changes')->save(['text' => 'Cambios'], 'es');

        expect(Storage::disk('remote')->get('content/_drafts/blog/_changes/default.es.txt'))->toContain('Text: Cambios');
    });
});

describe('visibility', function () {
    it('stores the content files as private', function () {
        RemoteApp();
        createPage();

        expect(Storage::disk('remote')->getVisibility('content/1_blog/default.txt'))->toBe('private')
            ->and(Storage::disk('remote')->getVisibility('content/.revision'))->toBe('private');
    });

    it('stores the content files of every language as private', function () {
        RemoteApp(languages: languages());
        createPage()->update(['text' => 'Hola'], 'es');

        expect(Storage::disk('remote')->getVisibility('content/1_blog/default.en.txt'))->toBe('private')
            ->and(Storage::disk('remote')->getVisibility('content/1_blog/default.es.txt'))->toBe('private');
    });

    it('stores the content files with the content extension of the site as private', function () {
        RemoteApp(options: ['content' => ['extension' => 'md']]);
        createPage();

        expect(Storage::disk('remote')->getVisibility('content/1_blog/default.md'))->toBe('private');
    });

    it('keeps the content files private when a page is sorted', function () {
        RemoteApp();
        $page = createPage();

        $page->changeNum(2);

        expect(Storage::disk('remote')->getVisibility('content/2_blog/default.txt'))->toBe('private');
    });

    it('stores the drafts and the changes as private', function () {
        $kirby = RemoteApp();
        $kirby->impersonate('kirby');

        $draft = $kirby->site()->createChild(['slug' => 'draft', 'template' => 'default', 'content' => ['title' => 'Draft']]);
        $page = createPage();
        $page->version('changes')->save(['text' => 'Draft text']);

        expect(Storage::disk('remote')->getVisibility('content/_drafts/draft/default.txt'))->toBe('private')
            ->and(Storage::disk('remote')->getVisibility('content/1_blog/_changes/default.txt'))->toBe('private');

        $draft->changeStatus('listed');

        expect(Storage::disk('remote')->getVisibility('content/2_draft/default.txt'))->toBe('private');
    });

    it('makes the content private when a page is unpublished', function () {
        RemoteApp();
        $page = createPage();

        $page->changeStatus('draft');

        expect(Storage::disk('remote')->getVisibility('content/_drafts/blog/default.txt'))->toBe('private');
    });

    it('stores the content as private', function () {
        RemoteApp(options: ['beebmx.storage' => ['content' => ['visibility' => 'private']]]);
        createPage();

        expect(Storage::disk('remote')->getVisibility('content/1_blog/default.txt'))->toBe('private');
    });

    it('stores the content of the users as private', function () {
        $kirby = RemoteApp(users: [['id' => 'john', 'email' => 'john@doe.co', 'role' => 'admin']]);
        $kirby->impersonate('kirby');

        $kirby->user('john@doe.co')->update(['city' => 'Monterrey']);

        expect(Storage::disk('remote')->getVisibility('accounts/john/user.txt'))->toBe('private');
    });
});

describe('disks', function () {
    it('stores the content and the private roots in their own disks', function () {
        $kirby = App(
            options: ['beebmx.storage' => [
                'content' => ['disk' => 'public'],
                'private' => ['disk' => 'private'],
                'disks' => [
                    'public' => ['driver' => 'memory'],
                    'private' => ['driver' => 'memory'],
                ],
            ]],
            users: [['id' => 'john', 'email' => 'john@doe.co', 'role' => 'admin']],
        );
        $kirby->impersonate('kirby');

        createPage();
        $kirby->user('john@doe.co')->update(['city' => 'Monterrey']);

        expect(Storage::disk('public')->exists('content/1_blog/default.txt'))->toBeTrue()
            ->and(Storage::disk('public')->exists('accounts/john/user.txt'))->toBeFalse()
            ->and(Storage::disk('private')->get('accounts/john/user.txt'))->toContain('City: Monterrey')
            ->and(Storage::disk('private')->exists('content/1_blog/default.txt'))->toBeFalse();
    });

    it('keeps the users in the accounts folder when the private roots are disabled', function () {
        $kirby = RemoteApp(
            options: ['beebmx.storage' => ['private' => ['disk' => false]]],
            users: [['id' => 'john', 'email' => 'john@doe.co', 'role' => 'admin']],
        );
        $kirby->impersonate('kirby');

        $user = $kirby->user('john@doe.co')->update(['city' => 'Monterrey']);

        expect($user->storage())->not->toBeInstanceOf(FilesystemStorage::class)
            ->and(Storage::disk('remote')->exists('accounts/john/user.txt'))->toBeFalse()
            ->and(file_get_contents($user->root().'/user.txt'))->toContain('City: Monterrey');
    });

    it('keeps the users in the accounts folder without private roots', function () {
        $kirby = RemoteApp(
            options: ['beebmx.storage' => ['private' => ['roots' => []]]],
            users: [['id' => 'john', 'email' => 'john@doe.co', 'role' => 'admin']],
        );
        $kirby->impersonate('kirby');

        $user = $kirby->user('john@doe.co')->update(['city' => 'Monterrey']);

        expect($user->storage())->not->toBeInstanceOf(FilesystemStorage::class);
    });

    it('stores the content after the prefix', function () {
        RemoteApp(options: ['beebmx.storage' => ['prefix' => 'storage.test']]);
        createPage();

        expect(Storage::disk('remote')->get('storage.test/content/1_blog/default.txt'))->toContain('Text: Hello');
    });

    it('stores the roots with the same paths they have in the project', function () {
        $kirby = App(
            options: ['beebmx.storage' => [
                'default' => 'remote',
                'prefix' => 'storage.test',
                'disks' => ['remote' => ['driver' => fn () => remoteAdapter()]],
            ]],
            users: [['id' => 'john', 'email' => 'john@doe.co', 'role' => 'admin']],
            roots: [
                'index' => tmp('project/public'),
                'base' => $base = tmp('project'),
                'content' => $base.'/content',
                'accounts' => $base.'/storage/accounts',
                'cache' => $base.'/storage/cache',
                'sessions' => $base.'/storage/sessions',
            ],
        );
        $kirby->impersonate('kirby');

        createPage();
        $kirby->user('john@doe.co')->update(['city' => 'Monterrey']);

        expect(Storage::disk('remote')->exists('storage.test/content/1_blog/default.txt'))->toBeTrue()
            ->and(Storage::disk('remote')->get('storage.test/storage/accounts/john/user.txt'))->toContain('City: Monterrey');
    });

    it('keeps everything in the folders of kirby with the local disk and a base root', function () {
        $kirby = App(roots: [
            'index' => tmp('project/public'),
            'base' => $base = tmp('project'),
            'content' => $base.'/content',
            'accounts' => $base.'/storage/accounts',
        ], users: [['id' => 'john', 'email' => 'john@doe.co', 'role' => 'admin']]);
        $kirby->impersonate('kirby');

        $page = createPage();
        $user = $kirby->user('john@doe.co')->update(['city' => 'Monterrey']);

        expect($page->storage())->not->toBeInstanceOf(FilesystemStorage::class)
            ->and($user->storage())->not->toBeInstanceOf(FilesystemStorage::class)
            ->and(file_get_contents($base.'/content/1_blog/default.txt'))->toContain('Text: Hello')
            ->and(file_get_contents($base.'/storage/accounts/john/user.txt'))->toContain('City: Monterrey');
    });
});
