<?php

namespace Beebmx\KirbyStorage\Session;

use Beebmx\KirbyStorage\Filesystem;
use Beebmx\KirbyStorage\Path;
use Kirby\Exception\LogicException;
use Kirby\Exception\NotFoundException;
use Kirby\Session\Store;
use League\Flysystem\FileAttributes;
use League\Flysystem\Visibility;

class FilesystemStore extends Store
{
    /**
     * @var array<string, true>
     */
    protected array $isLocked = [];

    /**
     * @param  string  $path  The path of the sessions root in the disk
     */
    public function __construct(
        protected Filesystem $disk,
        protected string $path,
    ) {}

    public function collectGarbage(): void
    {
        $now = time();

        foreach ($this->disk->listContents($this->path, false) as $item) {
            if ($item instanceof FileAttributes === false || preg_match('/^([0-9]+)\.([a-z0-9]+)\.sess$/', basename($item->path()), $matches) !== 1) {
                continue;
            }

            if ((int) $matches[1] < $now) {
                $this->destroy((int) $matches[1], $matches[2]);
            }
        }
    }

    public function createId(int $expiryTime): string
    {
        do {
            $id = static::generateId();
        } while ($this->exists($expiryTime, $id));

        $this->disk->put($this->file($expiryTime, $id), '', ['visibility' => Visibility::PRIVATE]);
        $this->lock($expiryTime, $id);

        return $id;
    }

    public function destroy(int $expiryTime, string $id): void
    {
        unset($this->isLocked[$this->name($expiryTime, $id)]);

        $this->disk->delete($this->file($expiryTime, $id));
    }

    public function exists(int $expiryTime, string $id): bool
    {
        return $this->disk->fileExists($this->file($expiryTime, $id));
    }

    public function get(int $expiryTime, string $id): string
    {
        $data = $this->disk->get($this->file($expiryTime, $id));

        if ($data === null) {
            throw new NotFoundException(
                key: 'session.filestore.notFound',
                data: ['name' => $this->name($expiryTime, $id)],
                fallback: 'Session file "'.$this->name($expiryTime, $id).'" does not exist',
                translate: false,
                httpCode: 404
            );
        }

        return $data;
    }

    public function lock(int $expiryTime, string $id): void
    {
        $this->isLocked[$this->name($expiryTime, $id)] = true;
    }

    public function set(int $expiryTime, string $id, string $data): void
    {
        $name = $this->name($expiryTime, $id);

        if (isset($this->isLocked[$name]) === false) {
            throw new LogicException(
                key: 'session.filestore.notLocked',
                data: ['name' => $name],
                fallback: 'Cannot write to session "'.$name.'", because it is not locked',
                translate: false,
                httpCode: 500
            );
        }

        $this->disk->put($this->file($expiryTime, $id), $data, ['visibility' => Visibility::PRIVATE]);
    }

    public function unlock(int $expiryTime, string $id): void
    {
        unset($this->isLocked[$this->name($expiryTime, $id)]);
    }

    protected function name(int $expiryTime, string $id): string
    {
        // protects against path traversal
        return $expiryTime.'.'.basename($id);
    }

    protected function file(int $expiryTime, string $id): string
    {
        return Path::join($this->path, $this->name($expiryTime, $id).'.sess');
    }
}
