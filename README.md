<p align="center">
<a href="https://github.com/beebmx/kirby-storage/actions/workflows/tests.yml"><img src="https://github.com/beebmx/kirby-storage/actions/workflows/tests.yml/badge.svg?branch=main" alt="Build Status"></a>
<a href="https://packagist.org/packages/beebmx/kirby-storage"><img src="https://poser.pugx.org/beebmx/kirby-storage/downloads" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/beebmx/kirby-storage"><img src="https://poser.pugx.org/beebmx/kirby-storage/v" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/beebmx/kirby-storage"><img src="https://poser.pugx.org/beebmx/kirby-storage/license" alt="License"></a>
</p>

# Storage for Kirby

`Storage` lets your `Kirby` site keep its content and files somewhere other than the `content` folder: Amazon S3 (or any S3 compatible service like
Cloudflare R2, DigitalOcean Spaces or MinIO), FTP, SFTP, another local folder, or any filesystem with a [Flysystem](https://flysystem.thephpleague.com/docs/) adapter.

Once it's configured, nothing changes for your templates and controllers: `$page->text()` reads the content from the disk, and `$file->url()` points to the disk.
When you need a disk yourself, the `Storage` facade works like the [filesystem of Laravel](https://laravel.com/docs/filesystem), and the `storage` field
lists, uploads and deletes the files of any disk from the Panel.

****

## Overview

- [1. Compatibility](#compatibility)
- [2. Installation](#installation)
- [3. Configuration](#configuration)
- [4. Content and files](#content-and-files)
- [5. Facade](#facade)
- [6. Helper](#helper)
- [7. Field](#field)
- [8. Console](#console)
- [9. Testing](#testing)
- [10. Options](#options)
- [11. License](#license)
- [12. Credits](#credits)

## Compatibility

| Version | Kirby 4 | Kirby 5 | Kirby 6 | PHP  |
|---------|:-------:|:-------:|:-------:|------|
| 1.x     |    ❌    |    ❌    |    ✅    | 8.4+ |

> [!NOTE]
> `Storage` uses the `storage` component of Kirby 6 and its Vue 3 Panel, and it's tested on PHP 8.4, 8.5 and 8.6.

## Installation

`Storage` depends on [Flysystem](https://flysystem.thephpleague.com/docs/), so it's installed with Composer:

```
composer require beebmx/kirby-storage
```

### Adapters

The `local` driver comes with `Storage`. The other drivers need their own Flysystem adapter:

| Driver   | Package                           | Install                                              |
|----------|-----------------------------------|------------------------------------------------------|
| `s3`     | `league/flysystem-aws-s3-v3`      | `composer require league/flysystem-aws-s3-v3`        |
| `ftp`    | `league/flysystem-ftp`            | `composer require league/flysystem-ftp`              |
| `sftp`   | `league/flysystem-sftp-v3`        | `composer require league/flysystem-sftp-v3`          |
| `memory` | `league/flysystem-memory`         | `composer require league/flysystem-memory`           |
| `scoped` | `league/flysystem-path-prefixing` | `composer require league/flysystem-path-prefixing`   |

The `prefix` option of the disks also needs `league/flysystem-path-prefixing`, and the `read-only` option needs `league/flysystem-read-only`.

## Configuration

The disks are set in your `config.php` file. The `local` disk is always there: it's the folder of your project, where Kirby already keeps everything.

```php
'beebmx.storage' => [
    'default' => 's3',
    'disks' => [
        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'), // optional, a CDN in front of the bucket
            'endpoint' => env('AWS_ENDPOINT'), // optional, for R2, Spaces, MinIO…
            'use_path_style_endpoint' => false,
        ],
    ],
],
```

> [!TIP]
> Kirby has no `env()` helper by itself. To keep the credentials of your disks in an `.env` file, we recommend [Kirby Env](https://github.com/beebmx/kirby-env).

### Default disk

The `default` disk is used by the facade, and by the [content and the private roots](#content-and-files) when they don't set their own disk.
It's `local` by default, so **installing `Storage` changes nothing** until you set another default disk:

```php
'beebmx.storage' => [
    'default' => 'local', // Kirby as usual: everything in its own folders
],
```

### Drivers

Every disk needs a `driver`, and they all accept these options:

| Option       | Description                                                                                  |
|--------------|----------------------------------------------------------------------------------------------|
| `url`        | The public URL of the disk. Files of the disk get their URL from it.                         |
| `visibility` | The visibility of new files: `public` or `private`.                                          |
| `prefix`     | A folder of the disk for all its paths.                                                      |
| `read-only`  | `true` to only read from the disk.                                                           |
| `throw`      | `true` to throw the Flysystem exceptions, instead of returning `false` or `null`.           |

#### Local

```php
'public' => [
    'driver' => 'local',
    'root' => fn ($kirby) => $kirby->root('index').'/storage',
    'url' => fn ($kirby) => $kirby->url('index').'/storage',
    'permissions' => [
        'file' => ['public' => 0644, 'private' => 0600],
        'dir' => ['public' => 0755, 'private' => 0700],
    ],
],
```

A `local` disk without a `root` is the folder of the project: the `base` root when your site sets one, or the `index` root. The `root` and `url` options of every disk can be closures that receive the Kirby instance.

#### S3

```php
's3' => [
    'driver' => 's3',
    'key' => 'your-key',
    'secret' => 'your-secret',
    'region' => 'us-east-1',
    'bucket' => 'your-bucket',
    'root' => 'site', // optional folder of the bucket
    'url' => 'https://cdn.example.com', // optional
    'endpoint' => 'https://<account>.r2.cloudflarestorage.com', // optional
    'use_path_style_endpoint' => false,
    'options' => [], // optional options for every upload, like ['CacheControl' => 'max-age=31536000']
],
```

Any other option is passed to the `S3Client` of the AWS SDK, or you can pass your own client with the `client` option.
Without a `url`, the URLs come from the bucket itself. S3 disks also support `temporaryUrl()`.

#### FTP

```php
'ftp' => [
    'driver' => 'ftp',
    'host' => 'ftp.example.com',
    'username' => 'your-username',
    'password' => 'your-password',
    'root' => '/public_html',
    'url' => 'https://example.com',
    // 'port' => 21, 'ssl' => true, 'passive' => true, 'timeout' => 30,
],
```

#### SFTP

```php
'sftp' => [
    'driver' => 'sftp',
    'host' => 'example.com',
    'username' => 'your-username',
    'password' => 'your-password', // or
    // 'privateKey' => '/path/to/private_key', 'passphrase' => 'your-passphrase',
    'root' => '/var/www/storage',
    'url' => 'https://example.com/storage',
    // 'port' => 22, 'timeout' => 10, 'hostFingerprint' => null, 'useAgent' => false,
],
```

#### Scoped

A folder of another disk, as a disk of its own:

```php
'avatars' => [
    'driver' => 'scoped',
    'disk' => 's3',
    'prefix' => 'users/avatars',
    'url' => 'https://cdn.example.com/users/avatars',
],
```

#### Memory

A disk that only lives during the request, useful for tests: `['driver' => 'memory']`.

#### Custom drivers

Any Flysystem adapter can be a driver. Register it with `extend()`, for example in a plugin:

```php
use Beebmx\KirbyStorage\Facades\Storage;
use Spatie\Dropbox\Client;
use Spatie\FlysystemDropbox\DropboxAdapter;

Storage::extend('dropbox', function (array $config, Kirby\Cms\App $kirby) {
    return new DropboxAdapter(new Client($config['token']));
});
```

```php
'dropbox' => [
    'driver' => 'dropbox',
    'token' => 'your-token',
],
```

Or set the `driver` as a closure right in your config:

```php
'dropbox' => [
    'driver' => fn (array $config) => new DropboxAdapter(new Client('your-token')),
],
```

The callback can return a Flysystem adapter, a Flysystem filesystem or a `Beebmx\KirbyStorage\Filesystem`.

## Content and files

`Storage` keeps the folders of Kirby in the disks in three groups:

| Group     | What                                                         | Disk                           | Visibility                    |
|-----------|--------------------------------------------------------------|--------------------------------|-------------------------------|
| `default` | Everything, when the other groups don't set their own disk   | `default`                      |                               |
| `content` | The site, the pages and their files                          | `content.disk`, or `default`   | `public` files (they can be `private`), `private` content files |
| `private` | The roots of Kirby that aren't content, like `accounts`      | `private.disk`, or `default`   | always `private`              |

```php
'beebmx.storage' => [
    'default' => 's3',
    'content' => [
        'disk' => null,          // null for the default disk, a disk name, or false for the folders of Kirby
        'visibility' => 'public', // or 'private'
    ],
    'private' => [
        'disk' => null,          // null for the default disk, a disk name, or false for the folders of Kirby
        'roots' => ['accounts', 'license', 'sessions'], // the roots of Kirby kept in the private disk
    ],
],
```

With only a `default` disk, everything goes to that disk. The `content` and `private` options can also be just a disk name: `'content' => 'cdn'`.

### Paths

Every folder keeps **the same path it has in your project**, no matter the driver: `local`, `s3` or any other. The paths come from the
[roots of Kirby](https://getkirby.com/docs/guide/configuration#custom-folder-setup), relative to the `base` root when your site sets one,
or to the `index` root:

| Model   | Default roots of Kirby                    | Disk                                      |
|---------|-------------------------------------------|-------------------------------------------|
| Site    | `content/site.txt`                        | `content/site.txt`                        |
| Page    | `content/1_blog/1_hello/post.txt`         | `content/1_blog/1_hello/post.txt`         |
| Draft   | `content/1_blog/_drafts/idea/post.txt`    | `content/1_blog/_drafts/idea/post.txt`    |
| Changes | `content/1_blog/_changes/blog.txt`        | `content/1_blog/_changes/blog.txt`        |
| File    | `content/1_blog/photo.jpg`                | `content/1_blog/photo.jpg`                |
| User    | `site/accounts/{id}/user.txt`             | `site/accounts/{id}/user.txt`             |

When your site changes its roots, the disks follow them. With these roots:

```php
echo new Kirby([
    'roots' => [
        'index' => __DIR__,
        'base' => $base = dirname(__DIR__),
        'content' => $base.'/content',
        'site' => $base.'/site',
        'accounts' => $base.'/storage/accounts',
        'cache' => $base.'/storage/cache',
        'sessions' => $base.'/storage/sessions',
    ],
])->render();
```

the content is in `content/…` and the accounts in `storage/accounts/…`. A root out of the project uses only its folder name (`accounts`).

The `prefix` option puts all the paths in a folder of the disk, like a bucket shared by many sites:

```php
'beebmx.storage' => [
    'prefix' => 'storage.test', // storage.test/content/… and storage.test/storage/accounts/…
],
```

### Content

When the content is in a disk, **the disk is its only source**: the site, its pages, drafts, templates, languages, files and users are found in the disk,
and nothing is read from or kept in the `content` and `accounts` folders. They can be empty, or not exist at all, which is what happens on every deploy of
platforms with an ephemeral filesystem, like Laravel Cloud. Your templates, controllers and page models don't change.

Multi-language sites work the same way, with a file for every language (`post.en.txt`, `post.es.txt`), and so do the changes of the Panel (`_changes`).

To move an existing site to its disks, upload its `content` folder with the [sync command](#console).

Listing a remote disk takes a few requests, so `Storage` keeps an index of the folders of every root in Kirby's cache, and the content it reads too.
Both are cached by the **revision** of the root: a small `.revision` file in the root of the disk (`content/.revision`) that changes with every change
made by Kirby. Every server checks it once per request, so several servers sharing the same disk always see the latest content. When you change
files of the disk without Kirby, run [`kirby storage:refresh`](#refreshing-the-disks) and every server reads the disk again.

Both caches can be set up like any cache of Kirby, or turned off:

```php
'beebmx.storage' => [
    'cache' => [
        'content' => true, // or false, or any Kirby cache setup, like ['type' => 'apcu']
        'index' => true,
    ],
],
```

### Files

Every file uploaded to the site is stored in the folder of its page in the disk, and its URL points to the disk when the disk has a `url` and the file is public:

```php
$page->image()->url(); // https://cdn.example.com/content/1_blog/1_hello/photo.jpg
```

Files only live in the disk. Their size and date come from the disk, and their bytes are only downloaded when Kirby needs them, to the `media` folder,
the same copy Kirby publishes: to read the dimensions of an image (`$file->width()`), to create its thumbnails, or to serve a file from `media`.
Videos and large files are never downloaded unless something asks for their bytes, and `media` is the only folder `Storage` writes to.

Thumbnails (`$file->resize()`, `$file->thumb()`, `srcset()`) keep their URLs of the `media` folder, and so do the private files (drafts, users or private
content) and the files of a disk without a `url`. To serve the thumbnails from a CDN as well, see [Kirby loves CDN](https://getkirby.com/docs/cookbook/performance/kirby-loves-cdn).

> [!NOTE]
> `Storage` sets the [`file::url`](https://getkirby.com/docs/reference/plugins/components/file-urls), `storage` and `thumb` components of Kirby. Other plugins that set them can't be used together with `Storage`.

### Private roots

The roots of `private.roots` are kept in the private disk, always with `private` visibility, so they are never accessible by a URL. By default they are
`accounts`, `license` and `sessions`:

- `accounts`: the content, credentials (`index.php`, `.htpasswd`) and avatar of every user live there, and the users are read from the disk, so they can
  log in after a deploy that wiped the `accounts` folder. The credentials are read as data, never run as PHP.
- `license`: the license file of Kirby (`site/config/.license`) is read from the disk, and stored there when the license is activated, reissued or
  removed in the Panel, so the site keeps its license after a deploy.
- `sessions`: the sessions of Kirby are stored in the disk (the `session::store` component of Kirby), with the same files Kirby writes in its folder,
  so users stay logged in after a deploy and on every server that shares the disk. A disk has no file locks: two requests of the same session
  at the same time can't wait for each other, the last one to write wins.

Other roots, like `cache` or `logs`, can be added to `private.roots`, and they are uploaded to the private disk with the [sync command](#console).

### Visibility

| Path                                   | Visibility                                    |
|----------------------------------------|-----------------------------------------------|
| The files of the content               | `content.visibility`: `public` by default     |
| The content files (`.txt`)             | always `private`                              |
| `_drafts` and `_changes`               | always `private`                              |
| The private roots                      | always `private`                              |

The content files (`post.txt`, `post.en.txt`, `photo.jpg.txt`…) are read by Kirby from the disk, so they are never public: their fields can't be read
by a URL, even the fields your templates don't show. Only the files of the content get the visibility of the content, for their URLs.

When a page is published or unpublished, its folder is moved and its files change their visibility. On S3, the visibility uses the ACLs of the objects, so the
bucket needs them enabled.

### Keeping the disks in sync

Kirby moves, renames and deletes the folders of the content by itself, so `Storage` does the same in the disk with hooks. When Kirby writes a file
locally for a moment (an upload, the credentials of a user), it's removed once it's in the disk:

| Action in Kirby                                    | Disk                                                               |
|----------------------------------------------------|--------------------------------------------------------------------|
| A file is uploaded or replaced                     | The file is uploaded                                               |
| A file is renamed                                  | The file is moved                                                  |
| A file is deleted                                  | The file is deleted                                                |
| A page is sorted, published or unpublished         | Its folder is moved, with its files and children                   |
| A page changes its slug or parent                  | Its folder is moved, with its files and children                   |
| A page is duplicated                               | Its content is copied, with its files and children when Kirby does |
| A page is deleted                                  | Its folder is deleted                                              |
| A user is created or changes its email, password…  | Its credentials are uploaded to the private disk                   |
| A user is deleted                                  | Its folder is deleted from the private disk                        |

## Facade

The `Storage` facade gives you the disks anywhere: templates, controllers, routes, hooks or your own classes. Without a disk, it uses the default disk:

```php
use Beebmx\KirbyStorage\Facades\Storage;

Storage::put('reports/2026.csv', $csv);
Storage::disk('s3')->put('avatars/john.jpg', $contents);

$csv = Storage::get('reports/2026.csv');
```

### Reading files

```php
Storage::get('file.txt');              // the contents, or null
Storage::json('data.json');            // the decoded JSON, or null
Storage::readStream('video.mp4');      // a stream
Storage::exists('file.txt');           // also: missing(), fileExists(), fileMissing(), directoryExists(), directoryMissing()
Storage::size('file.txt');             // in bytes
Storage::lastModified('file.txt');     // a timestamp
Storage::mimeType('file.txt');         // text/plain
Storage::checksum('file.txt');         // md5 by default
Storage::path('file.txt');             // the absolute path of local disks
```

### Writing files

```php
Storage::put('file.txt', 'Contents');
Storage::put('file.txt', $resource);                   // a stream
Storage::put('file.txt', 'Contents', 'private');       // with its visibility
Storage::putJson('data.json', ['name' => 'Kirby']);
Storage::prepend('log.txt', 'First line');
Storage::append('log.txt', 'Last line');

// local files, Kirby files and Kirby assets
$path = Storage::putFile('photos', '/path/to/photo.jpg');       // photos/{random name}.jpg
$path = Storage::putFileAs('photos', $page->image(), 'cover.jpg'); // photos/cover.jpg
$path = Storage::put('photos', $page->image());                 // like putFile()
```

### Managing files and directories

```php
Storage::copy('old.txt', 'new.txt');
Storage::move('old.txt', 'new.txt');
Storage::delete('file.txt');
Storage::delete(['file1.txt', 'file2.txt']);

Storage::files('photos');              // the files of a directory
Storage::allFiles('photos');           // with the files of its subdirectories
Storage::directories('photos');
Storage::allDirectories('photos');
Storage::makeDirectory('photos');
Storage::deleteDirectory('photos');
Storage::copyDirectory('photos', 'backup');
Storage::moveDirectory('photos', 'archive');

Storage::getVisibility('file.txt');    // public or private
Storage::setVisibility('file.txt', 'public');
```

### URLs and responses

```php
Storage::url('photos/cover.jpg');      // the url option of the disk + the path
Storage::temporaryUrl('report.pdf', new DateTimeImmutable('+5 minutes'));

// in a route or controller: a Kirby\Http\Response
return Storage::download('reports/2026.csv');
return Storage::download('reports/2026.csv', 'Report 2026.csv');
return Storage::response('photos/cover.jpg'); // shown in the browser
```

Disks without temporary URLs (like `local`) can have their own generator with a `temporary_url` closure in their config: `fn (string $path, DateTimeInterface $expiration, array $options) => '…'`.

### On-demand disks

```php
$disk = Storage::build([
    'driver' => 'local',
    'root' => '/path/to/folder',
]);

$disk = Storage::build('/path/to/folder'); // a local disk
```

### Flysystem

Any other method goes to the Flysystem filesystem of the disk, which you can also get with `getDriver()`:

```php
Storage::disk('s3')->getDriver();          // League\Flysystem\FilesystemOperator
Storage::disk('s3')->listContents('photos', true);
```

## Helper

The `storage()` helper returns a disk, or the manager of the disks without a name:

```php
storage('s3')->put('file.txt', 'Contents');
storage()->disk('s3')->url('file.txt');
storage()->put('file.txt', 'Contents'); // the default disk
```

## Field

The `storage` field lists the files of a folder of a disk, like the `filelist` field lists the files of a page. It has the same layouts, search,
pagination, batch deleting, drag and drop and upload dialog, so editors can manage the files of any disk, not only the default one:

```yaml
fields:
  documents:
    label: Documents
    type: storage
    disk: s3
    path: documents/{{ page.slug }}
    accept: .pdf, image/*
    layout: cards
    search: true
    max: 10
```

| Option       | Type             | Default             | Description                                                                         |
|--------------|------------------|---------------------|-------------------------------------------------------------------------------------|
| `disk`       | `string`         | the disk of the model | The disk of the files: the content disk for pages and the site, the private disk for users. |
| `path`       | `string`         | the folder of the model | The folder of the disk, after the `prefix`. It supports queries like `{{ page.slug }}` or `{{ site.title.slug }}`. |
| `recursive`  | `bool`           | `false`             | Lists the files of the subfolders too.                                              |
| `accept`     | `string`,`array` | `null`              | Accepted uploads: mime types and extensions, like the `accept` of a file input.     |
| `create`     | `bool`           | `true`              | `false` to disable the uploads.                                                     |
| `delete`     | `bool`           | `true`              | `false` to disable deleting files.                                                  |
| `overwrite`  | `bool`           | `false`             | Replaces files with the same name on upload.                                        |
| `visibility` | `string`         | `null`              | The visibility of the uploaded files: `public` or `private`.                        |
| `image`      | `bool`           | `true`              | Shows previews of the images when the disk has URLs.                                |
| `layout`     | `string`         | `list`              | `list`, `cardlets` or `cards`.                                                      |
| `size`       | `string`         | `auto`              | The size of the cards.                                                              |
| `search`     | `bool`           | `false`             | Shows the filter of the files.                                                      |
| `limit`      | `int`            | `20`                | Files per page.                                                                     |
| `min`        | `int`            | `null`              | The minimum number of files.                                                        |
| `max`        | `int`            | `null`              | The maximum number of files.                                                        |
| `batch`      | `bool`           | `false`             | Enables deleting many files at once.                                                |
| `empty`      | `string`         | `null`              | The text of the empty list.                                                         |

Without a `path`, the field lists the folder of its model, the same folder it has in Kirby: `content/1_blog/1_hello` for a page, `content` for the site
and `site/accounts/{id}` for a user. That folder works like the `filelist` field: its files are the files of the page, uploads are files of the page
(Kirby stores them in its folder and the disk), and deleting removes them from the page. The content files of Kirby are never listed, uploaded or deleted.

With a `path`, the field lists that folder of the disk: `path: documents/{{ page.slug }}` is `documents/hello`, not a page of the content. Its files are
only in the disk, and they are uploaded and deleted right away.

Uploading needs the `files.create` permission of the user role, and deleting the `files.delete` permission.

## Console

Sites that had content, files and users before `Storage` was installed can upload their `content` and `accounts` folders to their disks with the
[Kirby CLI](https://github.com/getkirby/cli). Once they are in the disks, the local folders aren't needed anymore:

```
kirby storage:sync            # uploads the files and the content that are not in the disks yet
kirby storage:sync --files    # only the files: the uploads of the site and the files of the private roots
kirby storage:sync --content  # only the content: the content files of the site, its pages, files and users
kirby storage:sync --force    # copies everything again
kirby storage:sync --verbose  # lists every copied file
```

Content files are copied even when they are empty, like the `user.txt` of a user without fields.

### Refreshing the disks

When the files of a disk change without Kirby (uploaded by hand, restored from a backup, or changed by another tool), every server keeps the index and
the content it cached until the revision of the root changes. `storage:refresh` replaces the revision of the content and the accounts, so every server
lists their folders and reads their content again:

```
kirby storage:refresh
```

### Changing disks

When a root changes its disk, `--from` copies it from its old disk to where the config keeps it now. Roots that are still in that disk are skipped,
so nothing is downloaded for nothing. To keep the accounts in Kirby's folders again, change the `private` disk and download them:

```php
'beebmx.storage' => [
    'content' => 'cdn',
    'private' => ['disk' => false], // or 'local', it was 'cdn'
],
```

```
kirby storage:sync --from=cdn              # copies storage/accounts from the cdn disk to Kirby's folder, the content stays in cdn
kirby storage:sync --from=cdn --to=local   # copies everything from the cdn disk to Kirby's folders, before changing the config
kirby storage:sync --from=cdn --to=r2      # copies everything from a disk to another one
kirby storage:sync --to=r2                 # copies Kirby's folders to another disk
```

The `local` disk is the folder of your project, so without a `prefix`, `--from=local` and `--to=local` are Kirby's folders. Every option above works
with `--from` and `--to` too, and the files Kirby ignores (`.DS_Store`, `.gitignore`… from its `content.ignore` option) are never copied, nor the failed logins
of the accounts (`.logins`), which Kirby only keeps in its own folder. `--from` and `--to` can't be the same disk.

The `sync` option sets the defaults of `storage:sync`, and `--from` and `--to` change them for a run:

```php
'beebmx.storage' => [
    'sync' => [
        'from' => 'cdn', // a disk name, or null for Kirby's folders
        'to' => null,    // a disk name, or null for the disks of the config
    ],
],
```

```
kirby storage:sync               # copies from the cdn disk; without the option, from Kirby's folders to the disks of the config
kirby storage:sync --from=local  # copies from Kirby's folders, as without the option
```

The same sync is available in PHP:

```php
(new Beebmx\KirbyStorage\Mirror(kirby()))->sync(files: true, content: true, force: false, from: null, to: null);
```

## Options

| Option                          |          Type           |                Default                | Description                                                                                         |
|:--------------------------------|:-----------------------:|:-------------------------------------:|:----------------------------------------------------------------------------------------------------|
| beebmx.storage.default          |        `string`         |                `local`                | The default disk.                                                                                   |
| beebmx.storage.disks            |         `array`         |                                       | The disks of the site. The `local` disk (the folder of the project) is always available.            |
| beebmx.storage.prefix           |        `string`         |                  `/`                  | The folder of the disks for all the paths of Kirby.                                                 |
| beebmx.storage.content.disk     | `string`,`null`,`false` |                 `null`                | The disk of the content: a disk name, `null` for the default disk, `false` for the content folder.  |
| beebmx.storage.content.visibility |       `string`        |                `public`               | The visibility of the files of the content: `public` or `private`. Content files, drafts and changes are always private. |
| beebmx.storage.private.disk     | `string`,`null`,`false` |                 `null`                | The disk of the private roots: a disk name, `null` for the default disk, `false` for Kirby's folders. |
| beebmx.storage.private.roots    |         `array`         | `['accounts', 'license', 'sessions']` | The roots of Kirby kept in the private disk.                                                        |
| beebmx.storage.sync.from        |     `string`,`null`     |                 `null`                | The disk `storage:sync` copies from by default, `null` for Kirby's folders.                         |
| beebmx.storage.sync.to          |     `string`,`null`     |                 `null`                | The disk `storage:sync` copies to by default, `null` for the disks of the config.                   |
| beebmx.storage.cache.content    |     `bool`,`array`      |                 `true`                | Caches the content read from the disks by their revision, with any Kirby cache setup.               |
| beebmx.storage.cache.index      |     `bool`,`array`      |                 `true`                | Caches the folders of the disks by their revision, with any Kirby cache setup.                      |

Here's an example with the content in a CDN bucket, the accounts in a private SFTP server, and a disk for the documents of the Panel:

```php
'beebmx.storage' => [
    'default' => 'local',
    'prefix' => 'example.com',
    'content' => ['disk' => 'cdn'],
    'private' => ['disk' => 'vault', 'roots' => ['accounts', 'license', 'sessions']],
    'disks' => [
        'cdn' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => 'auto',
            'bucket' => 'assets',
            'endpoint' => 'https://<account>.r2.cloudflarestorage.com',
            'url' => 'https://cdn.example.com',
        ],
        'vault' => [
            'driver' => 'sftp',
            'host' => 'files.example.com',
            'username' => 'kirby',
            'privateKey' => '/home/kirby/.ssh/id_ed25519',
            'root' => '/kirby',
        ],
        'documents' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => 'us-east-1',
            'bucket' => 'documents',
            'visibility' => 'private',
        ],
    ],
],
```

## Testing

Replace any disk with a temporary local folder, and check what your code stored with its assertions:

```php
use Beebmx\KirbyStorage\Facades\Storage;

it('stores the report', function () {
    Storage::fake('s3');

    // your code that stores the report…

    Storage::disk('s3')->assertExists('reports/2026.csv');
    Storage::disk('s3')->assertMissing('reports/2025.csv');
    Storage::disk('s3')->assertCount('reports', 1);
    Storage::disk('s3')->assertDirectoryEmpty('drafts');
});
```

`fake()` starts every time with an empty folder in the `cache` root, and `persistentFake()` keeps its files between tests.

## License

Licensed under the [MIT](LICENSE.md).

## Credits

- Fernando Gutierrez [@beebmx](https://github.com/beebmx)
- [Flysystem](https://flysystem.thephpleague.com/docs/) by The PHP League
- [All Contributors](../../contributors)
