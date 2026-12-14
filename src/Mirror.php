<?php

namespace Beebmx\KirbyStorage;

use Beebmx\KirbyStorage\Content\FilesystemStorage;
use Beebmx\KirbyStorage\Content\Index;
use Beebmx\KirbyStorage\Facades\Storage;
use Closure;
use InvalidArgumentException;
use Kirby\Cms\App;
use Kirby\Cms\File;
use Kirby\Cms\Files;
use Kirby\Cms\Language;
use Kirby\Cms\ModelWithContent;
use Kirby\Cms\Page;
use Kirby\Cms\Site;
use Kirby\Cms\Url;
use Kirby\Cms\User;
use Kirby\Cms\Users;
use Kirby\Content\PlainTextStorage;
use Kirby\Content\VersionId;
use Kirby\Filesystem\Dir;
use Kirby\Filesystem\F;
use Kirby\Toolkit\Str;
use League\Flysystem\FileAttributes;
use WeakMap;

class Mirror
{
    /**
     * @var WeakMap<Page, string>|null
     */
    protected static ?WeakMap $roots = null;

    public function __construct(protected App $kirby) {}

    public function storeFile(File $file): bool
    {
        $root = Path::rootOf($file);

        if (($disk = Config::storageOf($root, $this->kirby)) === null || is_file($file->root()) === false) {
            return false;
        }

        $path = Path::file($file);
        $stored = $disk->putFileAs(dirname($path), $file->root(), $file->filename(), [
            'visibility' => Config::visibility($root, $path, $this->kirby),
        ]) !== false;

        if ($stored) {
            Index::of($root, $this->kirby)?->put($path, (int) filesize($file->root()));
        }

        return $stored;
    }

    public function deleteFile(File $file): bool
    {
        if (($disk = Config::storageOf($root = Path::rootOf($file), $this->kirby)) === null) {
            return false;
        }

        $deleted = $disk->delete($path = Path::file($file));
        Index::of($root, $this->kirby)?->forget($path);

        return $deleted;
    }

    public function moveFile(File $old, File $new): bool
    {
        if (($disk = Config::storageOf(Path::rootOf($new), $this->kirby)) === null) {
            return false;
        }

        $from = Path::file($old);
        $to = Path::file($new);

        if ($from === $to) {
            return true;
        }

        if ($disk->fileExists($from)) {
            $moved = $disk->move($from, $to);
            $this->moveFileContent($old, $new, $disk);
            $this->flush(Path::rootOf($new));

            return $moved;
        }

        return $this->storeFile($new);
    }

    protected function moveFileContent(File $old, File $new, Filesystem $disk): void
    {
        $from = $old->storage();
        $to = $new->storage();

        if ($from instanceof FilesystemStorage === false || $to instanceof FilesystemStorage === false) {
            return;
        }

        foreach ($this->kirby->languages()->count() > 0 ? $this->kirby->languages() : [Language::single()] as $language) {
            foreach ([VersionId::latest(), VersionId::changes()] as $versionId) {
                $source = $from->diskPath($versionId, $language);
                $target = $to->diskPath($versionId, $language);

                if ($source !== $target && $disk->fileExists($source) && $disk->fileExists($target) === false) {
                    $disk->move($source, $target);
                }
            }
        }
    }

    public function rememberPage(Page $page): void
    {
        static::$roots ??= new WeakMap;
        static::$roots[$page] = $page->root();
    }

    public function movePage(Page $old, Page $new): void
    {
        $root = static::$roots[$old] ?? null;
        unset(static::$roots[$old]);

        if ($root === null || ($disk = Config::storageOf('content', $this->kirby)) === null) {
            return;
        }

        $from = Path::of($root, 'content', $this->kirby);
        $to = Path::model($new);

        if ($from === $to || $disk->directoryExists($from) === false) {
            return;
        }

        $disk->moveDirectory($from, $to);

        if (Config::visibility('content', $from, $this->kirby) !== Config::visibility('content', $to, $this->kirby)) {
            foreach ($disk->allFiles($to) as $path) {
                $disk->setVisibility($path, Config::visibility('content', $path, $this->kirby));
            }
        }

        $this->flush();
    }

    public function deletePage(Page $page): void
    {
        if (($disk = Config::storageOf('content', $this->kirby)) === null) {
            return;
        }

        $disk->deleteDirectory(Path::model($page));

        $this->flush();
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function duplicatePage(Page $original, string $slug, array $options = []): void
    {
        if (($disk = Config::storageOf('content', $this->kirby)) === null) {
            return;
        }

        // the same folder Kirby copies the page to
        $copy = new Page([
            'isDraft' => true,
            'kirby' => $this->kirby,
            'num' => null,
            'parent' => $original->parent(),
            'site' => $original->site(),
            'slug' => Url::slug($slug),
        ]);

        $from = Path::model($original);
        $to = Path::model($copy);

        if ($from === $to) {
            return;
        }

        $metas = $this->fileContentNames($original->files());
        $extension = '.'.$this->kirby->contentExtension();

        foreach ($disk->files($from, true) as $path) {
            $relative = ltrim(substr($path, strlen($from)), '/');
            $isChanges = str_starts_with($relative, '_changes/');
            $isNested = str_contains($relative, '/');
            $isMeta = in_array(basename($relative), $metas, true);

            $copied = match (true) {
                $isChanges => substr_count($relative, '/') === 1 && $isMeta === false,
                $isNested => ($options['children'] ?? false) === true,
                $isMeta => ($options['files'] ?? false) === true,
                str_ends_with($relative, $extension) => true,
                default => ($options['files'] ?? false) === true,
            };

            if ($copied === true) {
                $target = Path::join($to, $relative);
                $disk->copy($path, $target, Config::visibility('content', $target, $this->kirby));
            }
        }

        $this->flush();
    }

    /**
     * @return array<int, string> The local files that were uploaded
     */
    public function storeUser(User $user): array
    {
        if (($disk = Config::storageOf('accounts', $this->kirby)) === null || is_dir($user->root()) === false) {
            return [];
        }

        $directory = Path::model($user);
        $index = Index::of('accounts', $this->kirby);
        $stored = [];

        foreach (Dir::read($user->root(), []) as $name) {
            if (is_file($file = $user->root().'/'.$name) && $this->isContentFile($name) === false) {
                if ($disk->putFileAs($directory, $file, $name, ['visibility' => Config::visibility('accounts')]) !== false) {
                    $index?->put(Path::join($directory, $name), (int) filesize($file));
                    $stored[] = $file;
                }
            }
        }

        return $stored;
    }

    public function deleteUser(User $user): void
    {
        if (($disk = Config::storageOf('accounts', $this->kirby)) === null) {
            return;
        }

        $disk->deleteDirectory(Path::model($user));

        $this->flush('accounts');
    }

    /**
     * @param  bool  $files  Uploads the files: the uploads of the site and the files of the private roots
     * @param  bool  $content  Uploads the content: the content files of the site, its pages, files and users
     * @param  Closure|null  $progress  Called with the type (`file`, `content` or the private root), the path and if it was stored
     * @param  string|null  $from  Copies from this disk, instead of Kirby's folders, see `transfer()`
     * @param  string|null  $to  Copies to this disk, instead of the disks of the config
     * @return array{files: int, content: int, skipped: int}
     */
    public function sync(bool $files = true, bool $content = true, bool $force = false, ?Closure $progress = null, ?string $from = null, ?string $to = null): array
    {
        $stats = ['files' => 0, 'content' => 0, 'skipped' => 0];
        $progress ??= fn () => null;

        if ($from !== null && $from === $to) {
            throw new InvalidArgumentException('The sync copies from and to the same disk: "'.$from.'".');
        }

        // a disk in Kirby's folders, like `local`, is the same as no disk
        if ($from !== null && Storage::manager($this->kirby)->isKirbyRoot($from, 'content')) {
            $from = null;
        }

        if ($from !== null || $to !== null) {
            return $this->transfer($from, $to, $files, $content, $force, $progress);
        }

        foreach ($this->models() as $model) {
            $disk = Config::storageOf(Path::rootOf($model), $this->kirby);

            if ($disk === null) {
                continue;
            }

            if ($files && $model instanceof File) {
                $path = Path::file($model);
                $stored = ($force || $disk->fileMissing($path) || $disk->size($path) !== $model->asset()->size()) && $this->storeFile($model);

                $stats[$stored ? 'files' : 'skipped']++;
                $progress('file', $path, $stored);
            }

            // the content of the users is uploaded with the rest of the accounts
            if ($content && Path::rootOf($model) !== 'accounts') {
                $this->syncContent($model, $disk, $force, $stats, $progress);
            }
        }

        foreach (Config::privateRoots($this->kirby) as $root) {
            $this->syncRoot($root, $files, $content, $force, $stats, $progress);
        }

        $this->flush('content');
        $this->flush('accounts');

        return $stats;
    }

    /**
     * @return array{files: int, content: int, skipped: int}
     */
    protected function transfer(?string $from, ?string $to, bool $files, bool $content, bool $force, Closure $progress): array
    {
        $stats = ['files' => 0, 'content' => 0, 'skipped' => 0];

        foreach ($this->transfers($from, $to) as $root => [$source, $target]) {
            $base = Path::root($root, $this->kirby);
            $local = $this->kirby->root($root);

            if (is_string($local) === false) {
                continue;
            }

            foreach ($this->filesOf($root, $source, $base, $local) as $path => $file) {
                $type = $this->isContentFile(basename($path)) ? 'content' : 'files';

                if (($type === 'content' ? $content : $files) === false) {
                    continue;
                }

                $size = $source === null ? filesize($file) : $source->size($path);
                $destination = $target === null ? $local.substr($path, strlen($base)) : $path;
                $exists = $target === null
                    ? is_file($destination) && filesize($destination) === $size
                    : $target->fileExists($path) && $target->size($path) === $size;

                $copied = ($force || $exists === false) && match (true) {
                    $source === null => $target?->put($path, fopen($file, 'rb'), ['visibility' => Config::visibility($root, $path, $this->kirby)]) === true,
                    $target === null => $this->downloadFile($source, $path, $destination),
                    default => $this->copyFile($source, $target, $path, Config::visibility($root, $path, $this->kirby)),
                };

                $stats[$copied ? $type : 'skipped']++;
                $progress($type === 'content' ? 'content' : $root, $path, $copied);
            }

            // only the content and the accounts have an index
            if ($target !== null && in_array($root, ['content', 'accounts'], true)) {
                $this->flush($root);
            }
        }

        return $stats;
    }

    /**
     * @return array<string, array{0: Filesystem|null, 1: Filesystem|null}>
     */
    public function transfers(?string $from = null, ?string $to = null): array
    {
        $manager = Storage::manager($this->kirby);
        $roots = [];

        foreach (['content', ...Config::privateRoots($this->kirby)] as $root) {
            $place = fn (?Filesystem $disk) => $disk === null || $manager->isKirbyRoot($disk, $root) ? null : $disk;
            $source = $place($from === null ? null : $manager->disk($from));
            $target = $place($to === null ? Config::storageOf($root, $this->kirby) : $manager->disk($to));

            if ($source?->name() !== $target?->name() || ($source === null) !== ($target === null)) {
                $roots[$root] = [$source, $target];
            }
        }

        return $roots;
    }

    /**
     * @return array<string, string>
     */
    protected function filesOf(string $root, ?Filesystem $source, string $base, string $local): array
    {
        $files = [];

        if ($source === null) {
            foreach (is_file($local) ? [$local] : $this->localFiles($local) as $file) {
                if ($this->isIgnored(substr($file, strlen($local)), $root) === false) {
                    $files[Path::of($file, $root, $this->kirby)] = $file;
                }
            }

            return $files;
        }

        if ($source->fileExists($base)) {
            return [$base => $base];
        }

        foreach ($source->listContents($base, true) as $item) {
            $path = Path::join($item->path());

            // the revision belongs to the index of every disk, and the
            // files Kirby ignores (`.DS_Store`, `.gitignore`…) are skipped
            // in the disks as they are in Kirby's folders
            if ($item instanceof FileAttributes && $path !== Path::join($base, '.revision') && $this->isIgnored(substr($path, strlen($base)), $root) === false) {
                $files[$path] = $path;
            }
        }

        return $files;
    }

    protected function isIgnored(string $path, string $root): bool
    {
        $path = trim($path, '/');

        return ($root === 'accounts' && $path === '.logins')
            || array_intersect(explode('/', $path), $this->kirby->contentIgnore()) !== [];
    }

    protected function copyFile(Filesystem $source, Filesystem $target, string $path, string $visibility): bool
    {
        if (($stream = $source->readStream($path)) === null) {
            return false;
        }

        try {
            return $target->writeStream($path, $stream, ['visibility' => $visibility]);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    protected function downloadFile(Filesystem $disk, string $path, string $target): bool
    {
        if (($stream = $disk->readStream($path)) === null) {
            return false;
        }

        Dir::make(dirname($target));
        $temporary = dirname($target).'/.'.basename($target).'.'.Str::random(8);

        try {
            if (($file = fopen($temporary, 'wb')) === false) {
                return false;
            }

            $copied = stream_copy_to_stream($stream, $file) !== false;
            fclose($file);

            return $copied && rename($temporary, $target);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }

            F::remove($temporary);
        }
    }

    /**
     * @param  array{files: int, content: int, skipped: int}  $stats
     */
    protected function syncContent(ModelWithContent $model, Filesystem $disk, bool $force, array &$stats, Closure $progress): void
    {
        $local = new PlainTextStorage($model);
        $remote = new FilesystemStorage($model, $disk);

        foreach ($local->all() as $versionId => $language) {
            $path = $remote->diskPath($versionId, $language);
            $fields = $local->read($versionId, $language);

            // empty content files are uploaded too: their name is the template of
            // a page and keeps its folder in the disk, but the files of Kirby
            // only have a content file when they have fields
            $missing = is_file($local->contentFile($versionId, $language)) === false
                || ($model instanceof File && $fields === []);

            if ($missing || ($force === false && $disk->fileExists($path))) {
                $stats['skipped']++;
                $progress('content', $path, false);

                continue;
            }

            $remote->create($versionId, $language, $fields);
            $stats['content']++;
            $progress('content', $path, true);
        }
    }

    /**
     * @param  array{files: int, content: int, skipped: int}  $stats
     */
    protected function syncRoot(string $root, bool $files, bool $content, bool $force, array &$stats, Closure $progress): void
    {
        $disk = Config::storageOf($root, $this->kirby);
        $local = $this->kirby->root($root);

        if ($disk === null || is_string($local) === false || file_exists($local) === false) {
            return;
        }

        $users = $root === 'accounts' ? $this->userFiles() : [];

        foreach (is_file($local) ? [$local] : $this->localFiles($local) as $file) {
            if ($this->isIgnored(substr($file, strlen($local)), $root)) {
                continue;
            }

            // the content of the users (even when it's empty) is content,
            // their uploads are files of the site, the rest are files
            $type = $root === 'accounts' && $this->isContentFile(basename($file)) ? 'content' : 'files';

            if (in_array($file, $users, true) || ($type === 'content' ? $content : $files) === false) {
                continue;
            }

            $path = Path::of($file, $root, $this->kirby);
            $stored = ($force || $disk->fileMissing($path) || $disk->size($path) !== filesize($file))
                && $disk->put($path, fopen($file, 'rb'), ['visibility' => Config::visibility($root)]) === true;

            $stats[$stored ? $type : 'skipped']++;
            $progress($type === 'content' ? 'content' : $root, $path, $stored);
        }
    }

    public function flush(string $root = 'content'): void
    {
        FilesystemStorage::flush();

        Index::of($root, $this->kirby)?->refresh();
    }

    /**
     * @return array<int, string>
     */
    protected function fileContentNames(Files $files): array
    {
        $extension = $this->kirby->contentExtension();
        $codes = $this->kirby->multilang() ? $this->kirby->languages()->codes() : [null];
        $names = [];

        foreach ($files as $file) {
            foreach ($codes as $code) {
                $names[] = $file->filename().($code ? '.'.$code : '').'.'.$extension;
            }
        }

        return $names;
    }

    protected function isContentFile(string $name): bool
    {
        return str_ends_with($name, '.'.$this->kirby->contentExtension());
    }

    /**
     * @return array<int, string>
     */
    protected function localFiles(string $directory): array
    {
        $files = [];

        foreach (Dir::read($directory, $this->kirby->contentIgnore()) as $name) {
            $path = $directory.'/'.$name;

            if (is_dir($path)) {
                array_push($files, ...$this->localFiles($path));
            } elseif (is_file($path)) {
                $files[] = $path;
            }
        }

        return $files;
    }

    /**
     * @return array<int, string>
     */
    protected function userFiles(): array
    {
        $files = [];

        foreach ($this->localUsers() as $user) {
            foreach ($user->files() as $file) {
                $files[] = $file->root();
            }
        }

        return $files;
    }

    /**
     * @return iterable<ModelWithContent>
     */
    protected function models(): iterable
    {
        $site = $this->localSite();

        yield $site;
        yield from $site->files();

        foreach ($site->index(true) as $page) {
            yield $page;
            yield from $page->files();
        }

        foreach ($this->localUsers() as $user) {
            yield $user;
            yield from $user->files();
        }
    }

    protected function localSite(): Site
    {
        return new Site([
            'errorPageId' => $this->kirby->option('error', 'error'),
            'homePageId' => $this->kirby->option('home', 'home'),
            'url' => $this->kirby->url('index'),
        ]);
    }

    /**
     * @return iterable<User>
     */
    protected function localUsers(): iterable
    {
        $root = $this->kirby->root('accounts');

        return is_string($root) && is_dir($root) ? Users::load($root) : [];
    }
}
