<?php

use Beebmx\KirbyStorage\Facades\Storage;
use Kirby\Cms\App;

function blog(array $content = ['title' => 'Blog'])
{
    $kirby = App::instance();
    $kirby->impersonate('kirby');

    return $kirby->site()->createChild(['slug' => 'blog', 'template' => 'default', 'content' => $content])->changeStatus('listed');
}

function photo($page, string $filename = 'photo.jpg', string $content = 'image')
{
    return $page->createFile(['source' => localFile($filename, $content), 'filename' => $filename]);
}

describe('urls', function () {
    it('serves the files from the media folder by default', function () {
        App();
        $file = photo(blog());

        expect($file->url())->toBe($file->mediaUrl())
            ->and($file->url())->toStartWith('https://example.com/media/pages/blog/');
    });

    it('serves the files from the disk', function () {
        RemoteApp();
        $file = photo(blog());

        expect($file->url())->toBe('https://cdn.example.com/content/1_blog/photo.jpg');
    });

    it('serves the files from the disk of the content', function () {
        App(options: ['beebmx.storage' => [
            'content' => ['disk' => 'cdn'],
            'disks' => ['cdn' => ['driver' => 'memory', 'url' => 'https://files.example.com']],
        ]]);
        $file = photo(blog());

        expect($file->url())->toBe('https://files.example.com/content/1_blog/photo.jpg')
            ->and(Storage::disk('cdn')->get('content/1_blog/photo.jpg'))->toBe('image');
    });

    it('serves the files with the prefix', function () {
        RemoteApp(options: ['beebmx.storage' => ['prefix' => 'storage.test']]);
        $file = photo(blog());

        expect($file->url())->toBe('https://cdn.example.com/storage.test/content/1_blog/photo.jpg');
    });

    it('serves the files from the media folder when the disk has no url', function () {
        RemoteApp(url: false);
        $file = photo(blog());

        expect($file->url())->toBe($file->mediaUrl())
            ->and(Storage::disk('remote')->exists('content/1_blog/photo.jpg'))->toBeTrue();
    });

    it('serves the files from the media folder when the content is in the content folder', function () {
        RemoteApp(options: ['beebmx.storage' => ['content' => false]]);
        $file = photo(blog());

        expect($file->url())->toBe($file->mediaUrl())
            ->and(Storage::disk('remote')->exists('content/1_blog/photo.jpg'))->toBeFalse();
    });

    it('serves the private files from the media folder', function () {
        $kirby = RemoteApp(users: [['id' => 'john', 'email' => 'john@doe.co', 'role' => 'admin']]);
        $kirby->impersonate('kirby');

        $draft = $kirby->site()->createChild(['slug' => 'draft', 'template' => 'default']);
        $avatar = photo($kirby->user('john@doe.co'), 'avatar.jpg');

        expect(photo($draft)->url())->toBe($draft->file('photo.jpg')->mediaUrl())
            ->and($avatar->url())->toBe($avatar->mediaUrl())
            ->and(Storage::disk('remote')->getVisibility('content/_drafts/draft/photo.jpg'))->toBe('private')
            ->and(Storage::disk('remote')->getVisibility('accounts/john/avatar.jpg'))->toBe('private');
    });

    it('serves the files from the media folder when the content is private', function () {
        RemoteApp(options: ['beebmx.storage' => ['content' => ['visibility' => 'private']]]);
        $file = photo(blog());

        expect($file->url())->toBe($file->mediaUrl())
            ->and(Storage::disk('remote')->getVisibility('content/1_blog/photo.jpg'))->toBe('private');
    });

    it('serves the files of the site', function () {
        $kirby = RemoteApp();
        $kirby->impersonate('kirby');

        expect(photo($kirby->site(), 'logo.svg', '<svg/>')->url())->toBe('https://cdn.example.com/content/logo.svg');
    });
});

describe('hooks', function () {
    it('uploads new files', function () {
        RemoteApp();
        $file = photo(blog());

        expect(Storage::disk('remote')->get('content/1_blog/photo.jpg'))->toBe('image')
            ->and(Storage::disk('remote')->getVisibility('content/1_blog/photo.jpg'))->toBe('public')
            ->and(file_exists($file->root()))->toBeFalse()
            ->and(localFiles(App::instance()->root('content')))->toBe([]);
    });

    it('uploads replaced files', function () {
        RemoteApp();
        $file = photo(blog());

        $file->replace(localFile('photo.jpg', 'new image'));

        expect(Storage::disk('remote')->get('content/1_blog/photo.jpg'))->toBe('new image');
    });

    it('moves renamed files', function () {
        RemoteApp();
        $file = photo(blog())->update(['alt' => 'A photo']);

        $file->changeName('renamed');

        expect(diskFiles('content/1_blog'))->toBe(['content/1_blog/default.txt', 'content/1_blog/renamed.jpg', 'content/1_blog/renamed.jpg.txt']);
    });

    it('deletes files', function () {
        RemoteApp();
        $file = photo(blog());

        $file->delete();

        expect(Storage::disk('remote')->exists('content/1_blog/photo.jpg'))->toBeFalse();
    });

    it('moves pages when their slug changes', function () {
        $kirby = RemoteApp();
        $page = blog(['title' => 'Blog', 'text' => 'Hello']);
        photo($page);

        $page->changeSlug('news');

        expect(diskFiles())->toBe(['content/1_news/default.txt', 'content/1_news/photo.jpg', 'content/1_news/photo.jpg.txt'])
            ->and($kirby->page('news')->text()->value())->toBe('Hello')
            ->and($kirby->page('news')->file('photo.jpg')->url())->toBe('https://cdn.example.com/content/1_news/photo.jpg');
    });

    it('moves pages when they are sorted', function () {
        $kirby = RemoteApp();
        $blog = blog(['title' => 'Blog', 'text' => 'Hello']);
        $kirby->site()->createChild(['slug' => 'about', 'template' => 'default', 'content' => ['title' => 'About']])->changeStatus('listed');

        $blog->changeSort(2);

        expect(diskFiles())->toBe(['content/1_about/default.txt', 'content/2_blog/default.txt'])
            ->and($kirby->page('blog')->text()->value())->toBe('Hello');
    });

    it('moves pages when they are published and unpublished', function () {
        $kirby = RemoteApp();
        $kirby->impersonate('kirby');

        $page = $kirby->site()->createChild(['slug' => 'blog', 'template' => 'default', 'content' => ['title' => 'Blog']]);
        photo($page);

        expect(diskFiles())->toBe(['content/_drafts/blog/default.txt', 'content/_drafts/blog/photo.jpg', 'content/_drafts/blog/photo.jpg.txt']);

        $page = $page->changeStatus('unlisted');

        expect(diskFiles())->toBe(['content/blog/default.txt', 'content/blog/photo.jpg', 'content/blog/photo.jpg.txt'])
            ->and(Storage::disk('remote')->getVisibility('content/blog/photo.jpg'))->toBe('public')
            ->and(Storage::disk('remote')->getVisibility('content/blog/photo.jpg.txt'))->toBe('private')
            ->and(Storage::disk('remote')->getVisibility('content/blog/default.txt'))->toBe('private');

        $page->changeStatus('draft');

        expect(diskFiles())->toBe(['content/_drafts/blog/default.txt', 'content/_drafts/blog/photo.jpg', 'content/_drafts/blog/photo.jpg.txt'])
            ->and(Storage::disk('remote')->getVisibility('content/_drafts/blog/photo.jpg'))->toBe('private')
            ->and(Storage::disk('remote')->getVisibility('content/_drafts/blog/photo.jpg.txt'))->toBe('private');
    });

    it('moves the children of pages', function () {
        RemoteApp();
        $page = blog();
        $page->createChild(['slug' => 'post', 'template' => 'default', 'content' => ['title' => 'Post']]);

        $page->changeSlug('news');

        expect(diskFiles())->toBe(['content/1_news/_drafts/post/default.txt', 'content/1_news/default.txt']);
    });

    it('moves pages to another parent', function () {
        $kirby = RemoteApp();
        $blog = blog();
        $archive = $kirby->site()->createChild(['slug' => 'archive', 'template' => 'default', 'content' => ['title' => 'Archive']]);
        $post = $blog->createChild(['slug' => 'post', 'template' => 'default', 'content' => ['title' => 'Post']]);
        photo($post);

        $post->move($archive);

        expect(diskFiles())->toBe([
            'content/1_blog/default.txt',
            'content/_drafts/archive/_drafts/post/default.txt',
            'content/_drafts/archive/_drafts/post/photo.jpg',
            'content/_drafts/archive/_drafts/post/photo.jpg.txt',
            'content/_drafts/archive/default.txt',
        ]);
    });

    it('deletes pages with their files and children', function () {
        RemoteApp();
        $page = blog();
        photo($page);
        $page->createChild(['slug' => 'post', 'template' => 'default', 'content' => ['title' => 'Post']]);

        $page->delete(force: true);

        expect(diskFiles())->toBe([]);
    });

    it('duplicates the content of pages', function () {
        $kirby = RemoteApp();
        $page = blog(['title' => 'Blog', 'text' => 'Hello']);
        photo($page)->update(['alt' => 'A photo']);
        $page->createChild(['slug' => 'post', 'template' => 'default', 'content' => ['title' => 'Post']]);

        $copy = $page->duplicate('copy');

        expect(diskFiles('content/_drafts/copy'))->toBe(['content/_drafts/copy/default.txt'])
            ->and(Storage::disk('remote')->getVisibility('content/_drafts/copy/default.txt'))->toBe('private')
            ->and($copy->text()->value())->toBe('Hello')
            ->and($kirby->page('copy')->text()->value())->toBe('Hello');
    });

    it('duplicates pages with their files and children', function () {
        RemoteApp();
        $page = blog(['title' => 'Blog', 'text' => 'Hello']);
        photo($page)->update(['alt' => 'A photo']);
        $page->createChild(['slug' => 'post', 'template' => 'default', 'content' => ['title' => 'Post']]);

        $copy = $page->duplicate('copy', ['files' => true, 'children' => true]);

        expect(diskFiles('content/_drafts/copy'))->toBe([
            'content/_drafts/copy/_drafts/post/default.txt',
            'content/_drafts/copy/default.txt',
            'content/_drafts/copy/photo.jpg',
            'content/_drafts/copy/photo.jpg.txt',
        ])
            ->and(Storage::disk('remote')->getVisibility('content/_drafts/copy/photo.jpg'))->toBe('private')
            ->and($copy->file('photo.jpg')->alt()->value())->toBe('A photo')
            ->and($copy->childrenAndDrafts()->first()->title()->value())->toBe('Post');
    });

    it('does nothing when the files and content stay in the content folder', function () {
        $kirby = App();
        $page = blog();
        photo($page);

        $page->changeSlug('news');

        expect(Storage::disk('local')->allFiles('content'))->toBe(['content/1_news/default.txt', 'content/1_news/photo.jpg', 'content/1_news/photo.jpg.txt'])
            ->and($kirby->page('news')->file('photo.jpg')->url())->toStartWith('https://example.com/media/pages/news/');
    });
});

describe('users', function () {
    it('stores the credentials of the users in the private disk', function () {
        $kirby = RemoteApp();
        $kirby->impersonate('kirby');

        $user = $kirby->users()->create(['id' => 'john', 'email' => 'john@doe.co', 'role' => 'admin', 'password' => 'secret-password']);

        expect(Storage::disk('remote')->get('accounts/john/index.php'))->toContain('john@doe.co')
            ->and(password_verify('secret-password', explode("\n", Storage::disk('remote')->get('accounts/john/.htpasswd'))[0]))->toBeTrue()
            ->and(is_dir($user->root()))->toBeFalse()
            ->and(Storage::disk('remote')->getVisibility('accounts/john/index.php'))->toBe('private')
            ->and(Storage::disk('remote')->getVisibility('accounts/john/.htpasswd'))->toBe('private');
    });

    it('updates the credentials of the users', function () {
        $kirby = RemoteApp();
        $kirby->impersonate('kirby');

        $user = $kirby->users()->create(['id' => 'john', 'email' => 'john@doe.co', 'role' => 'admin', 'password' => 'secret-password']);
        $user->changeEmail('jane@doe.co');

        expect(Storage::disk('remote')->get('accounts/john/index.php'))->toContain('jane@doe.co');
    });

    it('stores the credentials in the paths of the accounts root', function () {
        $kirby = RemoteApp();
        $kirby = $kirby->clone(['roots' => ['accounts' => $kirby->root('index').'/site/accounts']]);
        $kirby->impersonate('kirby');

        $kirby->users()->create(['id' => 'john', 'email' => 'john@doe.co', 'role' => 'admin', 'password' => 'secret-password']);

        expect(Storage::disk('remote')->exists('site/accounts/john/index.php'))->toBeTrue();
    });

    it('deletes users with their files', function () {
        $kirby = RemoteApp(users: [['id' => 'john', 'email' => 'john@doe.co', 'role' => 'admin'], ['id' => 'jane', 'email' => 'jane@doe.co', 'role' => 'admin']]);
        $kirby->impersonate('kirby');
        $user = $kirby->user('john@doe.co');
        photo($user, 'avatar.jpg');

        $user->delete();

        expect(diskFiles())->toBe([]);
    });
});
