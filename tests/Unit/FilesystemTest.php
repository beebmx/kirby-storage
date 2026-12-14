<?php

use Beebmx\KirbyStorage\Facades\Storage;
use Beebmx\KirbyStorage\Filesystem;
use Kirby\Http\Response;
use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\PathTraversalDetected;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\Visibility;

function memoryDisk(array $config = []): Filesystem
{
    App();

    return Storage::build(['driver' => 'memory', ...$config]);
}

describe('reading and writing', function () {
    it('writes and reads files', function () {
        $disk = memoryDisk();

        expect($disk->put('notes/hello.txt', 'Hello'))->toBeTrue()
            ->and($disk->get('notes/hello.txt'))->toBe('Hello')
            ->and($disk->exists('notes/hello.txt'))->toBeTrue()
            ->and($disk->exists('notes'))->toBeTrue()
            ->and($disk->missing('notes/bye.txt'))->toBeTrue()
            ->and($disk->fileExists('notes/hello.txt'))->toBeTrue()
            ->and($disk->fileMissing('notes'))->toBeTrue()
            ->and($disk->directoryExists('notes'))->toBeTrue()
            ->and($disk->directoryMissing('other'))->toBeTrue();
    });

    it('returns null for missing files', function () {
        expect(memoryDisk()->get('missing.txt'))->toBeNull();
    });

    it('throws for missing files when the disk throws', function () {
        memoryDisk(['throw' => true])->get('missing.txt');
    })->throws(UnableToReadFile::class);

    it('writes streams', function () {
        $disk = memoryDisk();
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, 'From a stream');
        rewind($stream);

        expect($disk->writeStream('stream.txt', $stream))->toBeTrue()
            ->and(stream_get_contents($disk->readStream('stream.txt')))->toBe('From a stream')
            ->and($disk->readStream('missing.txt'))->toBeNull();
    });

    it('reads and writes json', function () {
        $disk = memoryDisk();
        $disk->putJson('data.json', ['name' => 'Kirby', 'version' => 6]);

        expect($disk->json('data.json'))->toBe(['name' => 'Kirby', 'version' => 6])
            ->and($disk->json('missing.json'))->toBeNull();
    });

    it('prepends and appends content', function () {
        $disk = memoryDisk();
        $disk->append('log.txt', 'second');
        $disk->append('log.txt', 'third');
        $disk->prepend('log.txt', 'first');
        $disk->prepend('new.txt', 'only');

        expect($disk->get('log.txt'))->toBe("first\nsecond\nthird")
            ->and($disk->get('new.txt'))->toBe('only');
    });

    it('stores local files with a random name', function () {
        $disk = memoryDisk();
        $path = $disk->putFile('avatars', localFile('photo.JPG', 'image'));

        expect($path)->toStartWith('avatars/')->toEndWith('.jpg')
            ->and(strlen(basename($path)))->toBe(44)
            ->and($disk->get($path))->toBe('image');
    });

    it('stores local files with a name', function () {
        $disk = memoryDisk();

        expect($disk->putFileAs('avatars', localFile('photo.jpg', 'image'), 'john.jpg'))->toBe('avatars/john.jpg')
            ->and($disk->putFileAs('/', localFile('cv.pdf', 'pdf')))->toBe('cv.pdf')
            ->and($disk->get('avatars/john.jpg'))->toBe('image')
            ->and($disk->putFileAs('avatars', '/does/not/exist.jpg'))->toBeFalse();
    });

    it('stores kirby files', function () {
        $kirby = App();
        $kirby->impersonate('kirby');
        $page = $kirby->site()->createChild(['slug' => 'blog', 'template' => 'default']);
        $file = $page->createFile(['source' => localFile('photo.jpg', 'image'), 'filename' => 'photo.jpg']);
        $disk = Storage::build(['driver' => 'memory']);

        expect($disk->put('images', $file))->toEndWith('.jpg')
            ->and($disk->putFileAs('images', $file))->toBe('images/photo.jpg')
            ->and($disk->get('images/photo.jpg'))->toBe('image');
    });

    it('returns the information of a file', function () {
        $disk = memoryDisk();
        $disk->put('hello.txt', 'Hello');

        expect($disk->size('hello.txt'))->toBe(5)
            ->and($disk->lastModified('hello.txt'))->toBeGreaterThan(time() - 10)
            ->and($disk->mimeType('hello.txt'))->toBe('text/plain')
            ->and($disk->mimeType('missing.txt'))->toBeFalse()
            ->and($disk->checksum('hello.txt'))->toBe(md5('Hello'))
            ->and($disk->checksum('missing.txt'))->toBeFalse();
    });

    it('changes the visibility of files', function () {
        $disk = memoryDisk();
        $disk->put('public.txt', 'Hello', 'public');
        $disk->put('private.txt', 'Hello', ['visibility' => 'private']);

        expect($disk->getVisibility('public.txt'))->toBe(Visibility::PUBLIC)
            ->and($disk->getVisibility('private.txt'))->toBe(Visibility::PRIVATE)
            ->and($disk->setVisibility('private.txt', 'public'))->toBeTrue()
            ->and($disk->getVisibility('private.txt'))->toBe('public');
    });

    it('rejects paths outside of the disk', function () {
        memoryDisk(['throw' => true])->put('../outside.txt', 'Hello');
    })->throws(PathTraversalDetected::class);
});

describe('managing files', function () {
    it('deletes one or many files', function () {
        $disk = memoryDisk();
        $disk->put('a.txt', 'a');
        $disk->put('b.txt', 'b');
        $disk->put('c.txt', 'c');

        expect($disk->delete('a.txt'))->toBeTrue()
            ->and($disk->delete(['b.txt', 'c.txt']))->toBeTrue()
            ->and($disk->files())->toBe([]);
    });

    it('copies and moves files', function () {
        $disk = memoryDisk();
        $disk->put('a.txt', 'a');

        expect($disk->copy('a.txt', 'copy/a.txt'))->toBeTrue()
            ->and($disk->move('a.txt', 'moved/a.txt'))->toBeTrue()
            ->and($disk->allFiles())->toBe(['copy/a.txt', 'moved/a.txt']);
    });

    it('lists files and directories', function () {
        $disk = memoryDisk();
        $disk->put('root.txt', '1');
        $disk->put('blog/post.txt', '2');
        $disk->put('blog/2026/old.txt', '3');

        expect($disk->files())->toBe(['root.txt'])
            ->and($disk->files('blog'))->toBe(['blog/post.txt'])
            ->and($disk->allFiles())->toBe(['blog/2026/old.txt', 'blog/post.txt', 'root.txt'])
            ->and($disk->directories())->toBe(['blog'])
            ->and($disk->allDirectories())->toBe(['blog', 'blog/2026'])
            ->and($disk->listContents('blog'))->toHaveCount(2);
    });

    it('creates and deletes directories', function () {
        $disk = memoryDisk();
        $disk->put('blog/post.txt', 'post');

        expect($disk->makeDirectory('empty'))->toBeTrue()
            ->and($disk->directoryExists('empty'))->toBeTrue()
            ->and($disk->deleteDirectory('blog'))->toBeTrue()
            ->and($disk->exists('blog/post.txt'))->toBeFalse();
    });

    it('copies and moves directories', function () {
        $disk = memoryDisk();
        $disk->put('blog/post.txt', 'post');
        $disk->put('blog/2026/old.txt', 'old');

        $disk->copyDirectory('blog', 'news', recursive: false);
        expect($disk->allFiles('news'))->toBe(['news/post.txt']);

        $disk->moveDirectory('blog', 'archive');
        expect($disk->allFiles())->toBe(['archive/2026/old.txt', 'archive/post.txt', 'news/post.txt'])
            ->and($disk->directoryExists('blog'))->toBeFalse();
    });
});

describe('urls', function () {
    it('returns the url of a file', function () {
        $disk = memoryDisk(['url' => 'https://cdn.example.com/assets/']);

        expect($disk->hasUrl())->toBeTrue()
            ->and($disk->url('/blog/my photo.jpg'))->toBe('https://cdn.example.com/assets/blog/my%20photo.jpg');
    });

    it('throws when the disk has no url', function () {
        $disk = memoryDisk();

        expect($disk->hasUrl())->toBeFalse();

        $disk->url('photo.jpg');
    })->throws(RuntimeException::class, 'has no URL');

    it('returns temporary urls with a generator', function () {
        $disk = memoryDisk(['temporary_url' => fn (string $path, DateTimeInterface $expiration) => 'https://cdn.example.com/'.$path.'?expires='.$expiration->getTimestamp()]);

        expect($disk->temporaryUrl('photo.jpg', new DateTimeImmutable('@1700000000')))->toBe('https://cdn.example.com/photo.jpg?expires=1700000000');
    });

    it('throws when the disk has no temporary urls', function () {
        memoryDisk()->temporaryUrl('photo.jpg', new DateTimeImmutable('+5 minutes'));
    })->throws(RuntimeException::class, 'temporary URLs');
});

describe('responses', function () {
    it('returns a response with the file', function () {
        $disk = memoryDisk();
        $disk->put('docs/report.txt', 'Report');

        $response = $disk->response('docs/report.txt');

        expect($response)->toBeInstanceOf(Response::class)
            ->and($response->body())->toBe('Report')
            ->and($response->type())->toBe('text/plain')
            ->and($response->headers()['Content-Disposition'])->toStartWith('inline; filename="report.txt"');
    });

    it('returns a download response', function () {
        $disk = memoryDisk();
        $disk->put('docs/report.txt', 'Report');

        expect($disk->download('docs/report.txt', 'Año 2026.txt')->headers()['Content-Disposition'])
            ->toBe('attachment; filename="ano-2026.txt"; filename*=UTF-8\'\''.rawurlencode('Año 2026.txt'));
    });

    it('returns a not found response for missing files', function () {
        expect(memoryDisk()->response('missing.txt')->code())->toBe(404);
    });
});

describe('local disks', function () {
    it('returns the absolute path of a file', function () {
        App();
        $root = tmp('local');
        $disk = Storage::build($root);

        $disk->put('notes/hello.txt', 'Hello');

        expect($disk->isLocal())->toBeTrue()
            ->and($disk->path('notes/hello.txt'))->toBe($root.'/notes/hello.txt')
            ->and(file_get_contents($root.'/notes/hello.txt'))->toBe('Hello');
    });

    it('returns the path as it is for remote disks', function () {
        expect(memoryDisk()->path('/notes/hello.txt'))->toBe('notes/hello.txt');
    });
});

describe('disk', function () {
    it('exposes its name, configuration and driver', function () {
        App(options: ['beebmx.storage.disks' => ['remote' => ['driver' => 'memory', 'url' => 'https://cdn.example.com']]]);
        $disk = Storage::disk('remote');

        expect($disk->name())->toBe('remote')
            ->and($disk->driverName())->toBe('memory')
            ->and($disk->config('url'))->toBe('https://cdn.example.com')
            ->and($disk->config('missing', 'default'))->toBe('default')
            ->and($disk->config())->toHaveKey('driver')
            ->and($disk->getDriver())->toBeInstanceOf(Flysystem::class);
    });

    it('passes other calls to flysystem', function () {
        $disk = new Filesystem(new Flysystem(new InMemoryFilesystemAdapter));
        $disk->put('hello.txt', 'Hello');

        expect($disk->read('hello.txt'))->toBe('Hello')
            ->and($disk->has('hello.txt'))->toBeTrue();
    });

    it('has assertions for testing', function () {
        $disk = memoryDisk();
        $disk->put('docs/a.txt', 'a');

        $disk->assertExists('docs/a.txt')
            ->assertExists(['docs/a.txt'], 'a')
            ->assertMissing('docs/b.txt')
            ->assertCount('docs', 1)
            ->assertDirectoryEmpty('empty');
    });
});
