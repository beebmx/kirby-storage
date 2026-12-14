<?php

use Beebmx\KirbyStorage\Cms\File as DiskFile;
use Beebmx\KirbyStorage\Cms\Site as DiskSite;
use Beebmx\KirbyStorage\Content\Credentials;
use Beebmx\KirbyStorage\Facades\Storage;
use Kirby\Cms\Media;
use Kirby\Cms\Page;
use Kirby\Data\Data;
use Kirby\Data\PHP;
use Kirby\Exception\DuplicateException;
use League\Flysystem\Filesystem;

/**
 * Writes a content file in the remote disk, as Kirby writes it
 */
function onDisk(string $path, array|string $content = []): void
{
    (new Filesystem(remoteAdapter()))->write($path, is_array($content) ? Data::encode($content, 'txt') : $content);
}

/**
 * A small JPEG image
 */
function jpeg(int $width = 40, int $height = 20): string
{
    $image = imagecreatetruecolor($width, $height);
    ob_start();
    imagejpeg($image);

    return (string) ob_get_clean();
}

/**
 * A site that only lives in the remote disk
 */
function diskSite(): void
{
    onDisk('content/site.txt', ['title' => 'From the disk']);
    onDisk('content/logo.svg', '<svg/>');
    onDisk('content/1_blog/blog.txt', ['title' => 'Blog']);
    onDisk('content/1_blog/photo.jpg', jpeg());
    onDisk('content/1_blog/photo.jpg.txt', ['alt' => 'A photo']);
    onDisk('content/1_blog/1_hello/default.txt', ['title' => 'Hello', 'text' => 'World']);
    onDisk('content/1_blog/_drafts/next/default.txt', ['title' => 'Next']);
    onDisk('content/about/default.txt', ['title' => 'About']);
    onDisk('content/_drafts/secret/default.txt', ['title' => 'Secret']);
}

describe('reading', function () {
    it('finds the site, its pages, drafts and files in the disk without a content folder', function () {
        diskSite();
        $kirby = RemoteApp();

        expect(localFiles($kirby->root('content')))->toBe([])
            ->and($kirby->site())->toBeInstanceOf(DiskSite::class)
            ->and($kirby->site()->title()->value())->toBe('From the disk')
            ->and($kirby->site()->children()->keys())->toBe(['blog', 'about'])
            ->and($kirby->site()->drafts()->keys())->toBe(['secret'])
            ->and($kirby->site()->files()->keys())->toBe(['logo.svg'])
            ->and($kirby->page('blog')->isListed())->toBeTrue()
            ->and($kirby->page('blog')->num())->toBe(1)
            ->and($kirby->page('blog')->intendedTemplate()->name())->toBe('blog')
            ->and($kirby->page('about')->isUnlisted())->toBeTrue()
            ->and($kirby->page('blog/hello')->text()->value())->toBe('World')
            ->and($kirby->page('blog')->drafts()->first()->title()->value())->toBe('Next')
            ->and($kirby->page('blog')->file('photo.jpg')->alt()->value())->toBe('A photo')
            ->and(localFiles($kirby->root('content')))->toBe([]);
    });

    it('keeps the page models of the site', function () {
        diskSite();
        Page::$models['blog'] = BlogPage::class;
        $kirby = RemoteApp();

        expect($kirby->page('blog'))->toBeInstanceOf(BlogPage::class)
            ->and($kirby->page('blog')->children()->first()->title()->value())->toBe('Hello');

        unset(Page::$models['blog']);
    });

    it('finds the templates of multi-language pages', function () {
        onDisk('content/1_blog/blog.en.txt', ['title' => 'Blog']);
        onDisk('content/1_blog/blog.es.txt', ['title' => 'Bitácora']);
        $kirby = RemoteApp(languages: languages());

        expect($kirby->page('blog')->intendedTemplate()->name())->toBe('blog')
            ->and($kirby->page('blog')->content('es')->title()->value())->toBe('Bitácora');
    });

    it('returns the size and date of the files from the disk without downloading them', function () {
        diskSite();
        $kirby = RemoteApp();
        $file = $kirby->page('blog')->file('photo.jpg');

        expect($file)->toBeInstanceOf(DiskFile::class)
            ->and($file->exists())->toBeTrue()
            ->and($file->size())->toBe(strlen(jpeg()))
            ->and($file->modified())->toBe(Storage::disk('remote')->lastModified('content/1_blog/photo.jpg'))
            ->and($file->type())->toBe('image')
            ->and($file->isResizable())->toBeTrue()
            ->and(localFiles($kirby->root('media')))->toBe([]);
    });

    it('downloads the original to media when its bytes are needed', function () {
        diskSite();
        $kirby = RemoteApp();
        $file = $kirby->page('blog')->file('photo.jpg');

        expect($file->width())->toBe(40)
            ->and($file->height())->toBe(20)
            ->and(file_get_contents($file->mediaRoot()))->toBe(jpeg())
            ->and(localFiles($kirby->root('content')))->toBe([]);
    });

    it('publishes the files of the disk to media', function () {
        diskSite();
        $kirby = RemoteApp(url: false);
        $file = $kirby->page('blog')->file('photo.jpg');

        $response = Media::link($kirby->page('blog'), $file->mediaHash(), 'photo.jpg');

        expect($response->code())->toBe(200)
            ->and(file_get_contents($file->mediaRoot()))->toBe(jpeg());
    });

    it('makes thumbs from the original of the disk', function () {
        diskSite();
        $kirby = RemoteApp();
        $file = $kirby->page('blog')->file('photo.jpg');

        $thumb = $file->resize(10);

        expect($thumb->width())->toBe(10)
            ->and(file_exists($thumb->root()))->toBeTrue()
            ->and(file_exists($file->mediaRoot()))->toBeTrue()
            ->and(localFiles($kirby->root('content')))->toBe([]);
    });
});

describe('servers', function () {
    it('caches the folders of the disk by its revision', function () {
        diskSite();
        $kirby = RemoteApp();
        expect($kirby->site()->children()->count())->toBe(2);

        // another server adds a page without changing the revision
        onDisk('content/3_news/default.txt', ['title' => 'News']);
        expect($kirby->clone()->site()->children()->count())->toBe(2);

        // another server adds a page with Kirby, which changes the revision
        Storage::disk('remote')->put('content/.revision', 'changed');
        expect($kirby->clone()->site()->children()->keys())->toBe(['blog', 'news', 'about']);
    });

    it('sees the changes of another server', function () {
        diskSite();
        $reader = RemoteApp();
        expect($reader->page('blog')->title()->value())->toBe('Blog');

        $writer = $reader->clone();
        $writer->impersonate('kirby');
        $writer->page('blog')->update(['title' => 'Changed']);

        expect($reader->clone()->page('blog')->title()->value())->toBe('Changed');
    });
});

describe('writing', function () {
    it('keeps the content folder empty while the content changes', function () {
        diskSite();
        $kirby = RemoteApp();
        $kirby->impersonate('kirby');
        $content = $kirby->root('content');

        $page = $kirby->site()->createChild(['slug' => 'news', 'template' => 'default', 'content' => ['title' => 'News']]);
        $page = $page->update(['text' => 'Updated']);
        $page->createFile(['source' => localFile('photo.jpg', jpeg()), 'filename' => 'photo.jpg']);
        $page = $page->changeStatus('listed');
        $page = $page->changeSlug('latest');
        $kirby->page('blog/hello')->changeTitle('Hello again');
        $kirby->page('about')->move($kirby->page('blog'));
        $kirby->page('blog')->duplicate('copy', ['files' => true, 'children' => true]);
        $kirby->page('blog')->file('photo.jpg')->changeName('cover');

        expect(localFiles($content))->toBe([])
            ->and(diskFiles('content/2_latest'))->toBe(['content/2_latest/default.txt', 'content/2_latest/photo.jpg', 'content/2_latest/photo.jpg.txt'])
            ->and(Storage::disk('remote')->exists('content/1_blog/about/default.txt'))->toBeTrue()
            ->and(Storage::disk('remote')->exists('content/1_blog/cover.jpg.txt'))->toBeTrue()
            ->and(Storage::disk('remote')->exists('content/_drafts/copy/1_hello/default.txt'))->toBeTrue();

        $fresh = $kirby->clone();

        expect($fresh->page('latest')->text()->value())->toBe('Updated')
            ->and($fresh->page('latest')->file('photo.jpg'))->not->toBeNull()
            ->and($fresh->page('blog/hello')->title()->value())->toBe('Hello again')
            ->and($fresh->page('blog/about')->title()->value())->toBe('About')
            ->and($fresh->page('blog')->file('cover.jpg')->alt()->value())->toBe('A photo')
            ->and($fresh->page('copy')->isDraft())->toBeTrue()
            ->and($fresh->page('copy')->children()->first()->title()->value())->toBe('Hello again');
    });

    it('finds the pages and files it just made in the same request', function () {
        $kirby = RemoteApp();
        $kirby->impersonate('kirby');

        $page = $kirby->site()->createChild(['slug' => 'blog', 'template' => 'default', 'content' => ['title' => 'Blog']]);
        $page->createFile(['source' => localFile('photo.jpg', jpeg()), 'filename' => 'photo.jpg']);
        $page = $page->changeStatus('listed')->changeSlug('news');

        expect($kirby->page('news')->file('photo.jpg'))->not->toBeNull()
            ->and($page->files()->count())->toBe(1);
    });

    it('rejects files that are already in the disk', function () {
        diskSite();
        $kirby = RemoteApp();
        $kirby->impersonate('kirby');

        $kirby->page('blog')->createFile(['source' => localFile('photo.jpg', 'other'), 'filename' => 'photo.jpg']);
    })->throws(DuplicateException::class);
});

describe('users', function () {
    it('finds the users in the disk and logs them in', function () {
        $kirby = RemoteApp();
        $kirby->impersonate('kirby');
        $kirby->users()->create(['id' => 'john', 'email' => 'john@doe.co', 'role' => 'admin', 'password' => 'secret-password', 'name' => 'John']);

        $fresh = $kirby->clone();
        $user = $fresh->user('john@doe.co');

        expect(localFiles($kirby->root('accounts')))->toBe([])
            ->and($fresh->users()->count())->toBe(1)
            ->and($user->name()->value())->toBe('John')
            ->and($user->role()->name())->toBe('admin')
            ->and($user->validatePassword('secret-password'))->toBeTrue();
    });

    it('changes the password of the users in the disk', function () {
        $kirby = RemoteApp();
        $kirby->impersonate('kirby');
        $kirby->users()->create(['id' => 'john', 'email' => 'john@doe.co', 'role' => 'admin', 'password' => 'secret-password']);

        $fresh = $kirby->clone();
        $fresh->impersonate('kirby');
        $fresh->user('john@doe.co')->changePassword('another-password');

        expect($kirby->clone()->user('john@doe.co')->validatePassword('another-password'))->toBeTrue()
            ->and(localFiles($kirby->root('accounts')))->toBe([]);
    });
});

describe('credentials', function () {
    it('reads the credentials Kirby writes without running them', function () {
        $php = "<?php\n\nreturn ".PHP::encode(['email' => "o'neil@doe.co", 'role' => 'admin', 'language' => 'en', 'nested' => [1, 2.5, true, null]]).";\n";

        expect(Credentials::decode($php))->toBe(['email' => "o'neil@doe.co", 'role' => 'admin', 'language' => 'en', 'nested' => [1, 2.5, true, null]]);
    });

    it('ignores credentials with code', function () {
        expect(Credentials::decode("<?php\n\nreturn ['email' => strtoupper('a')];"))->toBe([])
            ->and(Credentials::decode("<?php\n\nsystem('ls');"))->toBe([]);
    });
});

class BlogPage extends Page {}
