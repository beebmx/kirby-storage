<?php

namespace Beebmx\KirbyStorage\Fields;

use Beebmx\KirbyStorage\Config;
use Beebmx\KirbyStorage\Facades\Storage;
use Beebmx\KirbyStorage\Filesystem;
use Beebmx\KirbyStorage\Path;
use Kirby\Api\Api;
use Kirby\Cms\File;
use Kirby\Cms\Page;
use Kirby\Cms\Site;
use Kirby\Cms\User;
use Kirby\Exception\DuplicateException;
use Kirby\Exception\Exception;
use Kirby\Exception\InvalidArgumentException;
use Kirby\Exception\PermissionException;
use Kirby\Filesystem\F;
use Kirby\Form\Field\DisplayField;
use Kirby\Form\Mixin;
use Kirby\Reflection\Attributes\Prop;
use Kirby\Toolkit\I18n;
use Kirby\Toolkit\Str;
use League\Flysystem\FileAttributes;
use Throwable;

class StorageField extends DisplayField
{
    use Mixin\Batch;
    use Mixin\EmptyState;
    use Mixin\ItemLayout;
    use Mixin\ItemSize;
    use Mixin\Limit;
    use Mixin\Max;

    #[Prop]
    protected array|string|null $accept = null;

    #[Prop(export: false)]
    protected bool $create = true;

    #[Prop(export: false)]
    protected bool $delete = true;

    #[Prop]
    protected ?string $disk = null;

    #[Prop(export: false)]
    protected bool $image = true;

    #[Prop]
    protected ?int $min = null;

    #[Prop(export: false)]
    protected bool $overwrite = false;

    #[Prop(export: false)]
    protected ?string $path = null;

    #[Prop(export: false)]
    protected bool $recursive = false;

    #[Prop(export: 'searchable', getter: 'searchable')]
    protected bool $search = false;

    #[Prop(export: false)]
    protected ?string $visibility = null;

    /**
     * @var array<int, FileAttributes>|null
     */
    protected ?array $files = null;

    protected ?bool $kirbyFolder = null;

    /**
     * @var array<string, File>|null
     */
    protected ?array $modelFiles = null;

    public function accept(): ?string
    {
        $accept = is_array($this->accept) ? implode(',', $this->accept) : $this->accept;

        return $accept === null || trim($accept) === '' ? null : $accept;
    }

    public function api(): array
    {
        $field = $this;

        return [
            [
                'pattern' => '',
                'method' => 'GET',
                'action' => fn (): array => $field->state(),
            ],
            [
                'pattern' => 'upload',
                'method' => 'POST',
                'action' => function () use ($field): array {
                    // Kirby binds the actions of the field to its API
                    /** @var Api $api @phpstan-ignore varTag.nativeType */
                    $api = $this;

                    $field->ensureCan('create');

                    return $api->upload(
                        callback: fn (string $source, string $filename): array => $field->store($source, $filename),
                        single: false,
                        // authorizes every request before any (chunk) data is stored
                        preflight: fn (string $filename) => $field->ensureUploadable($filename),
                    );
                },
            ],
            [
                'pattern' => 'delete',
                'method' => 'DELETE',
                'action' => function () use ($field): bool {
                    /** @var Api $api @phpstan-ignore varTag.nativeType */
                    $api = $this;

                    return $field->deleteFiles((array) $api->requestBody('ids', []));
                },
            ],
        ];
    }

    public function can(string $action): bool
    {
        $enabled = match ($action) {
            'create' => $this->create,
            'delete' => $this->delete,
            default => false,
        };

        if ($enabled === false) {
            return false;
        }

        return $this->kirby()->user()?->role()->permissions()->for('files', $action) === true;
    }

    /**
     * @param  array<int, mixed>  $ids
     */
    public function deleteFiles(array $ids): bool
    {
        $this->ensureCan('delete');

        $ids = array_values(array_filter($ids, 'is_string'));

        if ($ids === []) {
            return true;
        }

        $min = $this->min() ?? 0;

        if ($this->total() - count($ids) < $min) {
            throw new Exception(
                message: I18n::template('error.field.filelist.min.'.I18n::form($min), null, [
                    'min' => $min,
                    'field' => $this->label(),
                ])
            );
        }

        $existing = array_map(fn (FileAttributes $file) => $file->path(), $this->files());
        $models = $this->modelFiles();

        foreach ($ids as $id) {
            $path = $this->filesystem()->normalize($id);

            if (in_array($path, $existing, true) === false) {
                throw new InvalidArgumentException(message: 'The file "'.$id.'" is not in the field "'.$this->name().'"');
            }

            // the files of the model are deleted by Kirby,
            // with their content, as the `filelist` field does
            $deleted = isset($models[$path])
                ? $models[$path]->delete()
                : $this->filesystem()->delete($path);

            if ($deleted === false) {
                throw new Exception(message: 'The file "'.$id.'" could not be deleted');
            }
        }

        $this->files = null;
        $this->modelFiles = null;

        return true;
    }

    public function disk(): ?string
    {
        return $this->disk ?? $this->filesystem()->name();
    }

    public function filesystem(): Filesystem
    {
        $manager = Storage::manager($this->kirby());

        if ($this->disk !== null) {
            return $manager->disk($this->disk);
        }

        return Config::diskOf(Path::rootOf($this->model()), $this->kirby()) ?? $manager->disk();
    }

    public function isKirbyFolder(): bool
    {
        return $this->kirbyFolder ??= $this->findKirbyFolder();
    }

    protected function findKirbyFolder(): bool
    {
        $kirby = $this->kirby();
        $manager = Storage::manager($kirby);
        $disk = $this->filesystem();
        $path = $this->path();

        foreach (array_unique(['content', 'accounts', ...Config::privateRoots($kirby)]) as $root) {
            if ($disk !== Config::diskOf($root, $kirby) && $manager->isKirbyRoot($disk, $root) === false) {
                continue;
            }

            $folder = Path::root($root, $kirby);

            if ($folder === '' || $path === $folder || str_starts_with($path.'/', $folder.'/')) {
                return true;
            }
        }

        return false;
    }

    public function isKirbyFile(string $path): bool
    {
        return F::extension($path) === $this->kirby()->contentExtension() && $this->isKirbyFolder();
    }

    public function isModelFolder(): bool
    {
        $model = $this->model();

        if ($model instanceof File) {
            return false;
        }

        $root = Path::rootOf($model);
        $disk = $this->filesystem();
        $isModelDisk = $disk === Config::diskOf($root, $this->kirby()) || Storage::manager($this->kirby())->isKirbyRoot($disk, $root);

        return $isModelDisk && $this->path() === Path::model($model);
    }

    /**
     * @throws PermissionException if the user can't upload or delete files
     */
    public function ensureCan(string $action): void
    {
        if ($this->can($action) === false) {
            throw new PermissionException(
                message: $action === 'create'
                    ? 'You are not allowed to upload files to the field "'.$this->name().'"'
                    : 'You are not allowed to delete files of the field "'.$this->name().'"'
            );
        }
    }

    public function errors(): array
    {
        $errors = [];

        if ($this->max !== null && $this->total() > $this->max) {
            $errors['max'] = I18n::template('error.field.filelist.max.'.I18n::form($this->max), null, [
                'max' => $this->max,
                'field' => $this->label(),
            ]);
        }

        if ($this->min !== null && $this->total() < $this->min) {
            $errors['min'] = I18n::template('error.field.filelist.min.'.I18n::form($this->min), null, [
                'min' => $this->min,
                'field' => $this->label(),
            ]);
        }

        return array_filter($errors);
    }

    /**
     * @return array<int, FileAttributes>
     */
    public function files(): array
    {
        if ($this->files !== null) {
            return $this->files;
        }

        $disk = $this->filesystem();
        $files = [];

        foreach ($disk->listContents($this->path(), $this->recursive) as $item) {
            if ($item instanceof FileAttributes === false) {
                continue;
            }

            $name = basename($item->path());

            if (str_starts_with($name, '.') || str_contains('/'.$item->path(), '/_changes/')) {
                continue;
            }

            if ($this->isKirbyFile($item->path())) {
                continue;
            }

            $files[] = $item;
        }

        return $this->files = $files;
    }

    public function image(): bool
    {
        return $this->image;
    }

    public function isFull(): bool
    {
        return $this->max !== null && $this->total() >= $this->max;
    }

    public function layout(): string
    {
        return match ($this->layout) {
            'cardlets', 'cards' => $this->layout,
            default => 'list',
        };
    }

    public function min(): ?int
    {
        return $this->min;
    }

    public function path(): string
    {
        $model = $this->model();

        if ($this->path !== null) {
            $path = $model->toString($this->path);

            return $this->filesystem()->normalize(Path::join(Config::prefix($this->kirby()), $path));
        }

        return Path::model($model);
    }

    public function page(): int
    {
        return max(1, (int) $this->kirby()->request()->get('page', 1));
    }

    public function props(): array
    {
        return [
            ...parent::props(),
            'accept' => $this->accept(),
            'layout' => $this->layout(),
        ];
    }

    public function searchable(): bool
    {
        return $this->search;
    }

    public function searchterm(): ?string
    {
        if ($this->searchable() === false) {
            return null;
        }

        $term = $this->kirby()->request()->get('searchterm');

        return is_string($term) && trim($term) !== '' ? trim($term) : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function state(): array
    {
        $files = $this->files();

        if (($term = $this->searchterm()) !== null) {
            $files = array_values(array_filter($files, fn (FileAttributes $file) => Str::contains(basename($file->path()), $term, true)));
        }

        $total = count($files);
        $limit = max(1, $this->limit());
        $page = min($this->page(), max(1, (int) ceil($total / $limit)));
        $offset = ($page - 1) * $limit;

        return [
            'columns' => [],
            'deletable' => $this->can('delete'),
            'models' => array_map(fn (FileAttributes $file) => $this->toItem($file), array_slice($files, $offset, $limit)),
            'pagination' => [
                'limit' => $limit,
                'offset' => $offset,
                'page' => $page,
                'total' => $total,
            ],
            'sortable' => false,
            'upload' => $this->upload(),
        ];
    }

    /**
     * @param  string|null  $mime  The detected mime type, guessed from the extension when it's not known yet
     *
     * @throws PermissionException if the user can't upload files
     * @throws InvalidArgumentException if the file is not accepted or its name is used by Kirby
     * @throws DuplicateException if a file with the same name exists
     * @throws Exception if the field is full
     */
    public function ensureUploadable(string $filename, ?string $mime = null): string
    {
        $this->ensureCan('create');

        $name = F::safeName($filename);

        if ($this->accepts($name, $mime) === false) {
            throw new InvalidArgumentException(message: 'The file "'.$name.'" is not accepted by the field "'.$this->name().'"');
        }

        if ($this->isFull()) {
            throw new Exception(message: 'The field "'.$this->name().'" already has the maximum number of files');
        }

        $path = Path::join($this->path(), $name);

        if ($this->isKirbyFile($path)) {
            throw new InvalidArgumentException(message: 'The file "'.$name.'" can\'t be uploaded to the field "'.$this->name().'", the name is used by Kirby');
        }

        if ($this->overwrite === false && $this->filesystem()->fileExists($path)) {
            throw new DuplicateException(message: 'A file with the name "'.$name.'" already exists');
        }

        return $path;
    }

    /**
     * @return array<string, mixed>
     */
    public function store(string $source, string $filename): array
    {
        $name = F::safeName($filename);
        $path = $this->ensureUploadable($name, F::mime($source));

        if ($this->isModelFolder()) {
            $this->storeInModel($source, $name);
        } else {
            $options = $this->visibility !== null ? ['visibility' => $this->visibility] : [];

            if ($this->filesystem()->putFileAs($this->path(), $source, $name, $options) === false) {
                throw new Exception(message: 'The file "'.$name.'" could not be uploaded');
            }
        }

        $this->files = null;
        $this->modelFiles = null;

        return $this->toItem(new FileAttributes($path, $this->filesystem()->size($path), null, time()));
    }

    protected function storeInModel(string $source, string $name): File
    {
        /** @var Page|Site|User $model */
        $model = $this->model();

        if (($file = $model->file($name)) !== null) {
            return $file->replace($source);
        }

        return $model->createFile(['source' => $source, 'filename' => $name]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toItem(FileAttributes $file): array
    {
        $path = $file->path();
        $name = basename($path);
        $model = $this->modelFiles()[$path] ?? null;
        $url = $model?->url() ?? $this->urlOf($path);
        $type = F::type($name);
        $size = $file->fileSize();

        return [
            'id' => $path,
            'filename' => $name,
            'text' => $name,
            'info' => $size !== null ? F::niceSize($size) : null,
            'image' => $this->image === true && $type === 'image' && $url !== null
                ? ['src' => $url, 'back' => 'pattern', 'cover' => false]
                : ['icon' => $this->iconFor($type), 'back' => 'black', 'color' => 'gray-500'],
            'link' => $model?->panel()->url(true) ?? $url,
            'target' => $model === null && $url !== null ? '_blank' : null,
            'mime' => $file->mimeType() ?? F::extensionToMime(F::extension($name)),
            'modified' => $file->lastModified(),
            'size' => $size,
            'url' => $url,
        ];
    }

    public function total(): int
    {
        return count($this->files());
    }

    /**
     * @return array<string, mixed>|false
     */
    public function upload(): array|false
    {
        if ($this->can('create') === false || $this->isFull()) {
            return false;
        }

        $max = $this->max !== null ? $this->max - $this->total() : null;

        return [
            'accept' => $this->accept() ?? '*',
            'attributes' => [],
            'max' => $max,
            'multiple' => $max === null || $max > 1,
            'preview' => [],
        ];
    }

    protected function accepts(string $filename, ?string $mime): bool
    {
        if (($accept = $this->accept()) === null || $accept === '*') {
            return true;
        }

        $extension = strtolower(F::extension($filename));
        $mime = strtolower($mime ?? (F::extensionToMime($extension) ?? ''));

        foreach (array_map('trim', explode(',', strtolower($accept))) as $rule) {
            $matches = match (true) {
                $rule === '' => false,
                str_starts_with($rule, '.') => $extension === ltrim($rule, '.'),
                str_ends_with($rule, '/*') => str_starts_with($mime, substr($rule, 0, -1)),
                default => $mime === $rule,
            };

            if ($matches) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, File>
     */
    protected function modelFiles(): array
    {
        if ($this->modelFiles !== null) {
            return $this->modelFiles;
        }

        $files = [];
        $model = $this->model();

        // the site, the pages and the users have files
        if ($this->isModelFolder() && method_exists($model, 'files')) {
            foreach ($model->files() as $file) {
                $files[Path::file($file)] = $file;
            }
        }

        return $this->modelFiles = $files;
    }

    protected function iconFor(string|false|null $type): string
    {
        return match ($type) {
            'image', 'video', 'audio', 'document', 'code', 'archive' => $type,
            default => 'file',
        };
    }

    protected function urlOf(string $path): ?string
    {
        $disk = $this->filesystem();

        if ($disk->hasUrl() === false) {
            return null;
        }

        try {
            return $disk->url($path);
        } catch (Throwable) {
            return null;
        }
    }
}
