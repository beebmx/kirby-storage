<?php

namespace Beebmx\KirbyStorage\Content;

use Closure;
use Kirby\Cms\App;
use Kirby\Cms\Inventory as KirbyInventory;
use Kirby\Cms\Page;
use Kirby\Cms\Pages;
use Kirby\Filesystem\Dir;
use Throwable;

class Inventory extends KirbyInventory
{
    /**
     * @var array<string, array{size: int, modified: int}|null>
     */
    protected array $entries = [];

    /**
     * @var array<int, string>|null
     */
    protected ?array $ignore = null;

    public function __construct(
        protected Index $index,
        string $dir,
        string $extension = 'txt',
        ?array $ignore = null,
        bool $multilang = false
    ) {
        $this->dir = rtrim($dir, '/');
        $this->extension = $extension;
        $this->multilang = $multilang;
        $this->ignore = $ignore;

        try {
            $this->entries = $index->entries($index->pathOf($this->dir));
        } catch (Throwable) {
            return;
        }

        // the same items Kirby reads from a folder, naturally sorted
        $items = array_values(array_diff(array_keys($this->entries), [...($ignore ?? Dir::$ignore), '.', '..']));
        natsort($items);

        foreach ($items as $item) {
            $item = (string) $item;

            if (str_starts_with($item, '.') || str_starts_with($item, '_')) {
                continue;
            }

            $ext = pathinfo($item, PATHINFO_EXTENSION);

            if ($ext === $this->extension && $this->entries[$item] !== null) {
                $filename = pathinfo($item, PATHINFO_FILENAME);

                if ($multilang === true) {
                    $filename = pathinfo($filename, PATHINFO_FILENAME);
                }

                $this->content[] = $filename;

                continue;
            }

            $this->items[$item] = $ext;
        }

        $this->content = array_unique($this->content);
    }

    public static function in(Index $index, string $dir, ?App $kirby = null): static
    {
        $kirby ??= App::instance();

        return new static($index, $dir, $kirby->contentExtension(), $kirby->contentIgnore(), $kirby->multilang());
    }

    public static function refresh(Page $page): void
    {
        if (($index = Index::of('content', $page->kirby())) === null) {
            return;
        }

        $inventory = static::in($index, $page->root(), $page->kirby());

        Closure::bind(function () use ($inventory) {
            $this->propertyData['children'] = $inventory->children();
            $this->propertyData['drafts'] = $inventory->drafts();
            $this->propertyData['files'] = $inventory->files();
        }, $page, Page::class)();
    }

    public static function attach(Page $page): Page
    {
        if (($index = Index::of('content', $page->kirby())) === null) {
            return $page;
        }

        $inventory = static::in($index, $page->root(), $page->kirby());

        Closure::bind(function () use ($inventory) {
            $this->inventory = $inventory;
            $this->children = null;
            $this->childrenAndDrafts = null;
            $this->files = null;
        }, $page, Page::class)();

        // Kirby reads the drafts from their folder, without the inventory
        $page->drafts = Pages::factory($inventory->drafts(), $page, true);

        return $page;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function drafts(): array
    {
        return $this->inventory($this->dir.'/_drafts')->children();
    }

    /**
     * @param  array<string, class-string>  $models
     * @return array<string, mixed>
     */
    protected function child(string $item, array $models): array
    {
        if ($separator = strpos($item, static::$numSeparator)) {
            $num = (int) substr($item, 0, $separator);
            $slug = substr($item, $separator + 1);
        }

        $root = $this->dir.'/'.$item;
        $inventory = $this->inventory($root);
        $extension = $this->extension;

        // in multi-language sites, the model is
        // set by the content file of the default language
        if ($this->multilang === true && $models !== []) {
            $extension = App::instance()->defaultLanguage()->code().'.'.$extension;
        }

        foreach (array_keys($models) as $name) {
            if ($inventory->hasFile($name.'.'.$extension)) {
                $model = $name;

                break;
            }
        }

        // without its root, Kirby finds it by the folders of its parents,
        // which stays right when a parent is renamed or moved
        return [
            'dirname' => $item,
            'model' => $model ?? null,
            'num' => $num ?? null,
            'slug' => $slug ?? $item,
            'template' => $inventory->template(),
            'children' => $inventory->children(),
            'drafts' => $inventory->drafts(),
            'files' => $inventory->files(),
        ];
    }

    protected function isDir(string $item): bool
    {
        return $this->dirs[$item] ??= array_key_exists($item, $this->entries) && $this->entries[$item] === null;
    }

    protected function hasFile(string $name): bool
    {
        return ($this->entries[$name] ?? null) !== null;
    }

    protected function inventory(string $dir): static
    {
        return new static($this->index, $dir, $this->extension, $this->ignore, $this->multilang);
    }
}
