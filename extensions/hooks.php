<?php

use Beebmx\KirbyStorage\Cms\Models;
use Beebmx\KirbyStorage\Config;
use Beebmx\KirbyStorage\Content\Index;
use Beebmx\KirbyStorage\Content\Inventory;
use Beebmx\KirbyStorage\Content\Scaffold;
use Beebmx\KirbyStorage\Mirror;
use Beebmx\KirbyStorage\Path;
use Kirby\Cms\App;
use Kirby\Cms\File;
use Kirby\Cms\Page;
use Kirby\Cms\Site;
use Kirby\Cms\User;
use Kirby\Exception\DuplicateException;

$mirror = fn (): Mirror => new Mirror(App::instance());

$stored = fn (string $root): bool => Config::storageOf($root, App::instance()) !== null;

$storeFile = function (File $file) use ($mirror, $stored) {
    $root = Path::rootOf($file);

    if ($mirror()->storeFile($file) && $stored($root)) {
        Scaffold::remove($file->root(), $root);
    }
};

$rememberPage = function (Page $page) use ($mirror) {
    $mirror()->rememberPage($page);
};

$movePage = function (Page $newPage, Page $oldPage) use ($mirror) {
    $mirror()->movePage($oldPage, $newPage);

    Inventory::attach($newPage);
};

$storeUser = function (?User $newUser = null, ?User $user = null) use ($mirror) {
    if (($user = $newUser ?? $user) === null) {
        return;
    }

    foreach ($mirror()->storeUser($user) as $file) {
        Scaffold::remove($file, 'accounts');
    }
};

return [
    'system.loadPlugins:after' => function () {
        Index::reset();
        Models::register(App::instance());
    },

    'file.create:before' => function (File $file) use ($stored) {
        if ($stored($root = Path::rootOf($file)) && Index::of($root)?->file(Path::file($file)) !== null) {
            throw new DuplicateException(key: 'file.duplicate', data: ['filename' => $file->filename()]);
        }
    },
    'file.create:after' => $storeFile,
    'file.replace:after' => fn (File $newFile) => $storeFile($newFile),
    'file.changeName:after' => function (File $newFile, File $oldFile) use ($mirror) {
        $mirror()->moveFile($oldFile, $newFile);
    },
    'file.delete:after' => function (bool $status, File $file) use ($mirror) {
        if ($status === true) {
            $mirror()->deleteFile($file);
        }
    },

    'page.changeNum:before' => $rememberPage,
    'page.changeNum:after' => $movePage,
    'page.changeSlug:before' => $rememberPage,
    'page.changeSlug:after' => $movePage,
    'page.changeStatus:before' => $rememberPage,
    'page.changeStatus:after' => $movePage,
    'page.move:before' => function (Page $page, Page|Site $parent) use ($mirror, $stored) {
        $mirror()->rememberPage($page);

        if ($stored('content')) {
            Scaffold::page($page);

            if ($parent instanceof Page) {
                Scaffold::page($parent);
            }

            Scaffold::children($parent);
        }
    },
    'page.move:after' => function (Page $newPage, Page $oldPage) use ($mirror, $stored) {
        $mirror()->movePage($oldPage, $newPage);

        if ($stored('content')) {
            Scaffold::clean($newPage->root());
            Inventory::attach($newPage);

            if (($parent = $newPage->parent()) !== null) {
                Inventory::attach($parent);
            }
        }
    },
    'page.duplicate:before' => function (Page $originalPage, string $input, array $options = []) use ($mirror, $stored) {
        $mirror()->duplicatePage($originalPage, $input, $options);

        if ($stored('content')) {
            Scaffold::page($originalPage);

            if (($parent = $originalPage->parent()) !== null) {
                Inventory::refresh($parent);
            }
        }
    },
    'page.duplicate:after' => function (Page $duplicatePage) use ($stored) {
        if ($stored('content')) {
            Scaffold::clean($duplicatePage->root());
            Inventory::attach($duplicatePage);
        }
    },
    'page.create:after' => function (Page $page) {
        Inventory::attach($page);
    },
    'page.delete:after' => function (bool $status, Page $page) use ($mirror) {
        if ($status === true) {
            $mirror()->deletePage($page);
        }
    },

    'user.create:after' => $storeUser,
    'user.changeEmail:after' => $storeUser,
    'user.changeLanguage:after' => $storeUser,
    'user.changeName:after' => $storeUser,
    'user.changePassword:after' => $storeUser,
    'user.changeRole:after' => $storeUser,
    'user.changeSecret:after' => $storeUser,
    'user.delete:after' => function (bool $status, User $user) use ($mirror) {
        if ($status === true) {
            $mirror()->deleteUser($user);
        }
    },
];
