<?php

use Beebmx\KirbyStorage\Path;
use Kirby\Exception\LogicException;

it('returns the path of the models as they are in kirby', function () {
    $kirby = App(users: [['id' => 'john', 'email' => 'john@doe.co', 'role' => 'admin']]);
    $kirby->impersonate('kirby');

    $blog = $kirby->site()->createChild(['slug' => 'blog', 'template' => 'default'])->changeStatus('listed');
    $post = $blog->createChild(['slug' => 'hello', 'template' => 'default'])->changeStatus('listed');
    $draft = $blog->createChild(['slug' => 'draft', 'template' => 'default']);
    $file = $post->createFile(['source' => localFile('photo.jpg'), 'filename' => 'photo.jpg']);

    expect(Path::model($kirby->site()))->toBe('content')
        ->and(Path::model($blog))->toBe('content/1_blog')
        ->and(Path::model($post))->toBe('content/1_blog/1_hello')
        ->and(Path::model($draft))->toBe('content/1_blog/_drafts/draft')
        ->and(Path::model($kirby->user('john@doe.co')))->toBe('accounts/john')
        ->and(Path::model($file))->toBe('content/1_blog/1_hello')
        ->and(Path::file($file))->toBe('content/1_blog/1_hello/photo.jpg');
});

it('returns the paths of the roots of kirby', function () {
    $kirby = App();

    expect(Path::root('content'))->toBe('content')
        ->and(Path::root('accounts'))->toBe('accounts')
        ->and(Path::base())->toBe(Path::normalize($kirby->root('index')));
});

it('returns the roots of kirby relative to the base root', function () {
    $kirby = App(roots: [
        'index' => tmp('project/public'),
        'base' => $base = tmp('project'),
        'content' => $base.'/content',
        'accounts' => $base.'/storage/accounts',
        'cache' => $base.'/storage/cache',
        'sessions' => $base.'/storage/sessions',
    ]);

    expect(Path::base())->toBe(Path::normalize($base))
        ->and(Path::root('content'))->toBe('content')
        ->and(Path::root('accounts'))->toBe('storage/accounts')
        ->and(Path::root('sessions'))->toBe('storage/sessions');
});

it('returns the accounts of the default roots of kirby in the site folder', function () {
    App(roots: [
        'index' => $index = tmp('project'),
        'content' => $index.'/content',
        'accounts' => $index.'/site/accounts',
    ]);

    expect(Path::root('accounts'))->toBe('site/accounts');
});

it('uses the folder name of the roots out of the project', function () {
    App(roots: ['accounts' => sys_get_temp_dir().'/elsewhere/accounts']);

    expect(Path::root('accounts'))->toBe('accounts');
});

it('adds the prefix to the paths', function () {
    $kirby = App(options: ['beebmx.storage.prefix' => '/storage.test/']);
    $kirby->impersonate('kirby');

    $blog = $kirby->site()->createChild(['slug' => 'blog', 'template' => 'default']);

    expect(Path::root('content'))->toBe('storage.test/content')
        ->and(Path::root('accounts'))->toBe('storage.test/accounts')
        ->and(Path::model($blog))->toBe('storage.test/content/_drafts/blog');
});

it('throws for paths out of the root', function () {
    $kirby = App();

    Path::of($kirby->root('accounts').'/john', 'content');
})->throws(LogicException::class, 'is not in the "content" root of Kirby');

it('checks if a path is unpublished', function () {
    expect(Path::isUnpublished('content/1_blog/_drafts/hello/post.txt'))->toBeTrue()
        ->and(Path::isUnpublished('content/1_blog/_changes/blog.txt'))->toBeTrue()
        ->and(Path::isUnpublished('content/1_blog/blog.txt'))->toBeFalse()
        ->and(Path::isUnpublished('content/my_drafts/blog.txt'))->toBeFalse();
});

it('normalizes local paths', function () {
    expect(Path::normalize('/var/www/site/../content/./blog/'))->toBe('/var/www/content/blog')
        ->and(Path::normalize('C:\\www\\content'))->toBe('C:/www/content');
});

it('joins paths', function () {
    expect(Path::join('', '/blog/', 'hello\\world', '', 'photo.jpg'))->toBe('blog/hello/world/photo.jpg')
        ->and(Path::join('', ''))->toBe('');
});
