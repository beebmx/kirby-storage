<?php

namespace Beebmx\KirbyStorage\Cms;

use Beebmx\KirbyStorage\Content\Index;
use Beebmx\KirbyStorage\Content\Inventory;
use Kirby\Cms\Files;
use Kirby\Cms\Inventory as KirbyInventory;
use Kirby\Cms\Pages;
use Kirby\Cms\Site as KirbySite;

class Site extends KirbySite
{
    public function inventory(): KirbyInventory
    {
        if ($this->inventory !== null) {
            return $this->inventory;
        }

        if (($index = Index::of('content', $this->kirby())) === null) {
            return parent::inventory();
        }

        return $this->inventory = Inventory::in($index, $this->root(), $this->kirby());
    }

    public function children(): Pages
    {
        if ($this->children instanceof Pages) {
            return $this->children;
        }

        return $this->children = $this->withFiles(Pages::factory($this->inventory()->children(), $this));
    }

    public function drafts(): Pages
    {
        if ($this->drafts instanceof Pages) {
            return $this->drafts;
        }

        $inventory = $this->inventory();

        if ($inventory instanceof Inventory === false) {
            return parent::drafts();
        }

        return $this->drafts = $this->withFiles(Pages::factory($inventory->drafts(), $this, true));
    }

    public function files(): Files
    {
        if ($this->files instanceof Files) {
            return $this->files;
        }

        $files = parent::files();
        File::swapFiles($this, children: false);

        return $files;
    }

    protected function withFiles(Pages $pages): Pages
    {
        foreach ($pages as $page) {
            File::swapFiles($page);
        }

        return $pages;
    }
}
