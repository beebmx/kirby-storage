<?php

use Beebmx\KirbyStorage\Facades\Storage;
use Beebmx\KirbyStorage\Fields\StorageField;
use Kirby\Cms\App;
use Kirby\Exception\DuplicateException;
use Kirby\Exception\Exception;
use Kirby\Exception\InvalidArgumentException;
use Kirby\Exception\PermissionException;
use Kirby\Filesystem\F;
use Kirby\Form\Field;
use Kirby\Form\Form;

function storagePage(string $slug = 'reports')
{
    $kirby = App::instance();
    $kirby->impersonate('kirby');

    return $kirby->site()->createChild(['slug' => $slug, 'template' => 'storage', 'content' => ['title' => 'Reports']]);
}

function storageField(string $name, $page = null): StorageField
{
    return Form::for($page ?? storagePage())->field($name);
}

function editorApp(array $permissions = []): App
{
    $kirby = RemoteApp(
        users: [['id' => 'editor', 'email' => 'editor@doe.co', 'role' => 'editor']],
        roles: [['name' => 'admin'], ['name' => 'editor', 'permissions' => ['files' => $permissions]]],
    );

    return $kirby;
}

it('is registered', function () {
    App();

    expect(Field::$types['storage'])->toBe(StorageField::class);
});

it('exports its props', function () {
    RemoteApp();
    $props = storageField('documents')->toArray();

    expect($props)->toMatchArray([
        'type' => 'storage',
        'disk' => 'remote',
        'accept' => '.pdf, image/*',
        'searchable' => true,
        'layout' => 'list',
        'saveable' => false,
    ]);
});

it('lists the files of the folder of the page by default', function () {
    RemoteApp();
    $page = storagePage();
    Storage::disk('remote')->put('content/_drafts/reports/q1.pdf', 'pdf');
    Storage::disk('remote')->put('content/_drafts/reports/.hidden', 'hidden');
    Storage::disk('remote')->put('content/_drafts/reports/2026/q2.pdf', 'pdf');

    $field = storageField('uploads', $page);

    expect($field->path())->toBe('content/_drafts/reports')
        ->and(array_column($field->state()['models'], 'id'))->toBe(['content/_drafts/reports/q1.pdf']);
});

it('lists the files of its path', function () {
    RemoteApp();
    Storage::disk('remote')->put('documents/reports/a.pdf', 'pdf');
    Storage::disk('remote')->put('documents/other/b.pdf', 'pdf');

    $field = storageField('documents');

    expect($field->path())->toBe('documents/reports')
        ->and(array_column($field->state()['models'], 'filename'))->toBe(['a.pdf']);
});

it('lists the files of subfolders', function () {
    RemoteApp();
    Storage::disk('remote')->put('assets/a.pdf', 'pdf');
    Storage::disk('remote')->put('assets/2026/b.pdf', 'pdf');

    $field = new StorageField(model: storagePage(), name: 'assets', disk: 'remote', path: 'assets', recursive: true);

    expect(array_column($field->state()['models'], 'id'))->toBe(['assets/2026/b.pdf', 'assets/a.pdf']);
});

it('returns the items of the files', function () {
    RemoteApp();
    $page = storagePage();
    Storage::disk('remote')->put('content/_drafts/reports/photo.jpg', 'image');
    Storage::disk('remote')->put('content/_drafts/reports/q1.pdf', 'pdf');

    [$photo, $pdf] = storageField('uploads', $page)->state()['models'];

    expect($photo)->toMatchArray([
        'id' => 'content/_drafts/reports/photo.jpg',
        'text' => 'photo.jpg',
        'info' => F::niceSize(5),
        'link' => 'https://cdn.example.com/content/_drafts/reports/photo.jpg',
        'target' => '_blank',
        'image' => ['src' => 'https://cdn.example.com/content/_drafts/reports/photo.jpg', 'back' => 'pattern', 'cover' => false],
    ])->and($pdf['image'])->toMatchArray(['icon' => 'document']);
});

it('returns items without links when the disk has no url', function () {
    RemoteApp(url: false);
    $page = storagePage();
    Storage::disk('remote')->put('content/_drafts/reports/photo.jpg', 'image');

    expect(storageField('uploads', $page)->state()['models'][0])->toMatchArray(['link' => null, 'url' => null, 'image' => ['icon' => 'image', 'back' => 'black', 'color' => 'gray-500']]);
});

it('paginates the files', function () {
    RemoteApp();
    foreach (['a', 'b', 'c'] as $name) {
        Storage::disk('remote')->put('documents/reports/'.$name.'.pdf', 'pdf');
    }

    $state = storageField('documents')->state();

    expect($state['pagination'])->toBe(['limit' => 2, 'offset' => 0, 'page' => 1, 'total' => 3])
        ->and($state['models'])->toHaveCount(2);
});

it('searches the files', function () {
    RemoteApp();
    $kirby = App::instance();
    Storage::disk('remote')->put('documents/reports/invoice.pdf', 'pdf');
    Storage::disk('remote')->put('documents/reports/report.pdf', 'pdf');
    $page = storagePage();

    $kirby = $kirby->clone(['request' => ['query' => ['searchterm' => 'INVOICE']]]);
    $kirby->impersonate('kirby');

    expect(array_column(storageField('documents', $kirby->page($page->id()))->state()['models'], 'filename'))->toBe(['invoice.pdf']);
});

it('lists the folder of the page in the content folder without its content', function () {
    App();
    $page = storagePage();
    $page->createFile(['source' => localFile('photo.jpg'), 'filename' => 'photo.jpg', 'content' => ['alt' => 'A photo']]);

    $field = storageField('local', App::instance()->page('reports'));

    expect($field->path())->toBe('content/_drafts/reports')
        ->and(Storage::disk('local')->files('content/_drafts/reports'))->toBe(['content/_drafts/reports/photo.jpg', 'content/_drafts/reports/photo.jpg.txt', 'content/_drafts/reports/storage.txt'])
        ->and(array_column($field->state()['models'], 'filename'))->toBe(['photo.jpg']);
});

describe('uploads', function () {
    it('stores uploaded files', function () {
        RemoteApp();

        $item = storageField('documents')->store(localFile('report.pdf', 'pdf'), 'Annual Report.pdf');

        expect($item['id'])->toBe('documents/reports/annual-report.pdf')
            ->and(Storage::disk('remote')->get('documents/reports/annual-report.pdf'))->toBe('pdf');
    });

    it('rejects files that are not accepted', function () {
        RemoteApp();

        storageField('documents')->store(localFile('notes.txt', 'text'), 'notes.txt');
    })->throws(InvalidArgumentException::class, 'is not accepted');

    it('accepts files by their mime type', function () {
        RemoteApp();

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');

        expect(storageField('documents')->store(localFile('photo.png', $png), 'photo.png')['id'])->toBe('documents/reports/photo.png');
    });

    it('stores the uploaded files in the folder of the page as files of the page', function () {
        RemoteApp();
        $page = storagePage();

        $item = storageField('uploads', $page)->store(localFile('report.pdf', 'pdf'), 'report.pdf');
        $file = App::instance()->page('reports')->file('report.pdf');

        expect($item['id'])->toBe('content/_drafts/reports/report.pdf')
            ->and($file)->not->toBeNull()
            ->and(file_exists($file->root()))->toBeFalse()
            ->and(Storage::disk('remote')->get('content/_drafts/reports/report.pdf'))->toBe('pdf')
            ->and(Storage::disk('remote')->getVisibility('content/_drafts/reports/report.pdf'))->toBe('private');
    });

    it('stores the uploaded files in the folder of a page of the content folder', function () {
        $kirby = App();
        $page = storagePage();

        storageField('local', $page)->store(localFile('report.pdf', 'pdf'), 'report.pdf');

        expect($kirby->page('reports')->file('report.pdf'))->not->toBeNull()
            ->and(file_get_contents($kirby->root('content').'/_drafts/reports/report.pdf'))->toBe('pdf');
    });

    it('stores the uploaded files after the prefix', function () {
        RemoteApp(options: ['beebmx.storage' => ['prefix' => 'storage.test']]);

        $item = storageField('documents')->store(localFile('report.pdf', 'pdf'), 'report.pdf');

        expect($item['id'])->toBe('storage.test/documents/reports/report.pdf');
    });

    it('rejects files with the same name', function () {
        RemoteApp();
        $field = storageField('documents');
        $field->store(localFile('report.pdf'), 'report.pdf');

        $field->store(localFile('report.pdf'), 'report.pdf');
    })->throws(DuplicateException::class);

    it('replaces files with the same name when it overwrites', function () {
        RemoteApp();
        $field = storageField('uploads');
        $field->store(localFile('report.pdf', 'old'), 'report.pdf');
        $field->store(localFile('report.pdf', 'new'), 'report.pdf');

        expect(Storage::disk('remote')->get('content/_drafts/reports/report.pdf'))->toBe('new')
            ->and(App::instance()->page('reports')->files()->count())->toBe(1);
    });

    it('rejects files when it is full', function () {
        RemoteApp();
        $field = storageField('uploads');
        $field->store(localFile('a.pdf'), 'a.pdf');
        $field->store(localFile('b.pdf'), 'b.pdf');

        expect($field->upload())->toBeFalse();

        $field->store(localFile('c.pdf'), 'c.pdf');
    })->throws(Exception::class, 'maximum number of files');

    it('returns the upload settings', function () {
        RemoteApp();
        $field = storageField('uploads');
        $field->store(localFile('a.pdf'), 'a.pdf');

        expect($field->upload())->toBe(['accept' => '*', 'attributes' => [], 'max' => 1, 'multiple' => false, 'preview' => []]);
    });

    it('can disable uploads', function () {
        RemoteApp();
        $field = storageField('readonly');

        expect($field->upload())->toBeFalse()
            ->and($field->can('create'))->toBeFalse();

        $field->store(localFile('a.pdf'), 'a.pdf');
    })->throws(PermissionException::class);

    it('needs the permission to create files', function () {
        $kirby = editorApp(['create' => false]);
        $page = storagePage();
        $kirby->impersonate('editor@doe.co');

        $field = storageField('uploads', $page);

        expect($field->upload())->toBeFalse();

        $field->store(localFile('a.pdf'), 'a.pdf');
    })->throws(PermissionException::class);

    it('checks the uploads of the field api before storing them', function (string $name, string $message) {
        $kirby = RemoteApp(options: ['api' => ['allowImpersonation' => true]]);
        $page = storagePage();
        $source = localFile($name, 'content');
        $kirby->impersonate('kirby');

        // the file is rejected by the preflight check, before the upload is moved
        $response = $kirby->api()->call('pages/'.$page->id().'/fields/documents/upload', 'POST', ['files' => ['file' => [
            'name' => $name,
            'tmp_name' => $source,
            'size' => filesize($source),
            'error' => 0,
            'type' => 'text/plain',
        ]]]);

        expect($response['status'])->toBe('error')
            ->and($response['message'])->toContain($message)
            ->and(Storage::disk('remote')->files('documents/reports'))->toBe([]);
    })->with([
        'not accepted' => ['notes.txt', 'is not accepted'],
        'accepted' => ['report.pdf', 'could not be moved'],
    ]);

    it('only accepts uploads of users who can create files', function () {
        $kirby = editorApp(['create' => false]);
        $page = storagePage();
        $kirby = $kirby->clone(['options' => ['api' => ['allowImpersonation' => true]]]);
        $kirby->impersonate('editor@doe.co');

        $kirby->api()->call('pages/'.$page->id().'/fields/uploads/upload', 'POST');
    })->throws(PermissionException::class);

    it('lists the files of the page without the content of kirby', function () {
        RemoteApp();
        $page = storagePage();
        $page->createFile(['source' => localFile('photo.jpg'), 'filename' => 'photo.jpg']);

        $models = storageField('uploads', $page)->state()['models'];

        expect(Storage::disk('remote')->files('content/_drafts/reports'))->toBe(['content/_drafts/reports/photo.jpg', 'content/_drafts/reports/photo.jpg.txt', 'content/_drafts/reports/storage.txt'])
            ->and(array_column($models, 'filename'))->toBe(['photo.jpg'])
            ->and($models[0]['link'])->toBe($page->file('photo.jpg')->panel()->url(true))
            ->and($models[0]['url'])->toBe($page->file('photo.jpg')->url());
    });

    it('rejects uploads with the names of the content files of kirby', function () {
        RemoteApp();
        $page = storagePage();

        storageField('uploads', $page)->store(localFile('storage.txt'), 'storage.txt');
    })->throws(InvalidArgumentException::class, 'the name is used by Kirby');
});

describe('deleting', function () {
    it('deletes files', function () {
        RemoteApp();
        $page = storagePage();
        Storage::disk('remote')->put('content/_drafts/reports/a.pdf', 'pdf');
        Storage::disk('remote')->put('content/_drafts/reports/b.pdf', 'pdf');
        Storage::disk('remote')->put('content/_drafts/reports/c.pdf', 'pdf');

        expect(storageField('uploads', $page)->deleteFiles(['content/_drafts/reports/a.pdf', 'content/_drafts/reports/b.pdf']))->toBeTrue()
            ->and(Storage::disk('remote')->files('content/_drafts/reports'))->toBe(['content/_drafts/reports/c.pdf', 'content/_drafts/reports/storage.txt']);
    });

    it('keeps the minimum number of files', function () {
        RemoteApp();
        $page = storagePage();
        Storage::disk('remote')->put('content/_drafts/reports/a.pdf', 'pdf');

        storageField('uploads', $page)->deleteFiles(['content/_drafts/reports/a.pdf']);
    })->throws(Exception::class);

    it('only deletes the files of the field', function () {
        RemoteApp();
        $page = storagePage();
        Storage::disk('remote')->put('content/_drafts/reports/a.pdf', 'pdf');
        Storage::disk('remote')->put('content/_drafts/reports/b.pdf', 'pdf');
        Storage::disk('remote')->put('secret.txt', 'secret');

        storageField('uploads', $page)->deleteFiles(['secret.txt']);
    })->throws(InvalidArgumentException::class, 'is not in the field');

    it('can disable deleting', function () {
        RemoteApp();
        $field = storageField('readonly');

        expect($field->state()['deletable'])->toBeFalse();

        $field->deleteFiles(['readonly/a.pdf']);
    })->throws(PermissionException::class);

    it('needs the permission to delete files', function () {
        $kirby = editorApp(['delete' => false]);
        $page = storagePage();
        Storage::disk('remote')->put('content/_drafts/reports/a.pdf', 'pdf');
        $kirby->impersonate('editor@doe.co');

        storageField('uploads', $page)->deleteFiles(['content/_drafts/reports/a.pdf']);
    })->throws(PermissionException::class);

    it('deletes the files of the page with kirby', function () {
        RemoteApp();
        $page = storagePage();
        $page->createFile(['source' => localFile('a.pdf'), 'filename' => 'a.pdf', 'content' => ['alt' => 'A']]);
        $page->createFile(['source' => localFile('b.pdf'), 'filename' => 'b.pdf']);

        storageField('uploads', $page)->deleteFiles(['content/_drafts/reports/a.pdf']);

        expect(App::instance()->page('reports')->file('a.pdf'))->toBeNull()
            ->and(Storage::disk('remote')->files('content/_drafts/reports'))->toBe(['content/_drafts/reports/b.pdf', 'content/_drafts/reports/b.pdf.txt', 'content/_drafts/reports/storage.txt']);
    });

    it('deletes files through the field api', function () {
        $kirby = RemoteApp();
        $page = storagePage();
        Storage::disk('remote')->put('content/_drafts/reports/a.pdf', 'pdf');
        Storage::disk('remote')->put('content/_drafts/reports/b.pdf', 'pdf');

        $kirby = $kirby->clone(['options' => ['api' => ['allowImpersonation' => true]]]);
        $kirby->impersonate('kirby');

        expect($kirby->api()->call('pages/'.$page->id().'/fields/uploads/delete', 'DELETE', ['body' => ['ids' => ['content/_drafts/reports/a.pdf']]]))->toBeTrue()
            ->and(Storage::disk('remote')->files('content/_drafts/reports'))->toBe(['content/_drafts/reports/b.pdf', 'content/_drafts/reports/storage.txt']);
    });
});

describe('validation', function () {
    it('reports too many or too few files', function () {
        RemoteApp();
        $page = storagePage();

        expect(storageField('uploads', $page)->errors())->toBe(['min' => 'The "Uploads" field requires at least one file']);

        foreach (['a', 'b', 'c'] as $name) {
            Storage::disk('remote')->put('content/_drafts/reports/'.$name.'.pdf', 'pdf');
        }

        expect(storageField('uploads', $page)->errors())->toBe(['max' => 'You must not add more than 2 files to the "Uploads" field']);
    });

    it('returns the state through the field api', function () {
        $kirby = RemoteApp(options: ['api' => ['allowImpersonation' => true]]);
        $page = storagePage();
        Storage::disk('remote')->put('content/_drafts/reports/a.pdf', 'pdf');

        $state = $kirby->api()->call('pages/'.$page->id().'/fields/uploads');

        expect($state)->toHaveKeys(['models', 'pagination', 'upload', 'deletable'])
            ->and($state['models'][0]['id'])->toBe('content/_drafts/reports/a.pdf');
    });
});
