# Changelog

All notable changes to `Storage` will be documented in this file.

## 1.0.2 - 2026-12-13

- Improved the README.

## 1.0.1 - 2026-12-13

- The `memory` driver needs `league/flysystem-memory` `^3.29`: older versions can't move a file onto an existing path, so pages that were renamed, moved or duplicated left their old files on the disk.

## 1.0.0 - 2026-12-13

- Initial release for Kirby 6 and PHP `^8.4`, built on [Flysystem](https://flysystem.thephpleague.com/docs/) `^3.29`.
- Added the disks of the site in the `beebmx.storage.disks` option, with the `local`, `s3`, `ftp`, `sftp`, `memory` and `scoped` drivers, custom drivers with `Storage::extend()` or a closure `driver`, and the `url`, `visibility`, `prefix`, `read-only`, `throw` and `temporary_url` options. The `local` disk is the folder of the project (the `base` or `index` root) and it's always available, and the `default` disk is `local`, so the site works as usual until another disk is set.
- Added the `Storage` facade and the `storage()` helper, with an API like the filesystem of Laravel: `disk()`, `build()`, `get()`, `json()`, `put()`, `putJson()`, `putFile()`, `putFileAs()`, `prepend()`, `append()`, `copy()`, `move()`, `delete()`, `files()`, `allFiles()`, `directories()`, `allDirectories()`, `makeDirectory()`, `deleteDirectory()`, `copyDirectory()`, `moveDirectory()`, `url()`, `temporaryUrl()`, `response()`, `download()` and more. `putFile()`, `putFileAs()` and `put()` accept local paths, Kirby files and Kirby assets, and `response()` and `download()` return Kirby responses.
- Added the `default`, `content` and `private` groups of disks: the content (site, pages and their files) goes to `beebmx.storage.content.disk`, the private roots of Kirby (`beebmx.storage.private.roots`, `accounts`, `license` and `sessions` by default) go to `beebmx.storage.private.disk`, and both use the `default` disk when they don't set their own.
- Added the paths of Kirby in the disks: every root keeps the same path it has in the project (relative to the `base` or `index` root), with the sorting numbers, `_drafts` and `_changes` folders of Kirby, after the `beebmx.storage.prefix` option.
- Added the visibility of the disks: the files of the content are `public` by default (`beebmx.storage.content.visibility`), while the content files (`.txt`), the drafts, the changes and the private roots are always `private`, so the fields of the pages can't be read by a URL.
- Added the content storage handler (the `storage` component of Kirby): the content of the site, pages, files and users is stored in their disks, for single and multi-language sites and the changes of the Panel. The disk is the only source of the content: the site, its pages, drafts, templates, files and users are found in the disk, and nothing is read from or kept in the `content` and `accounts` folders, so sites work on platforms that wipe the filesystem on every deploy, like Laravel Cloud, with no changes to their templates or page models.
- Added the index of the disks: the folders of every root are listed once and cached, with the content read from the disk, by the revision of the root (a `.revision` file in the disk that changes with every change), so several servers sharing a disk always see the latest content. Both caches are on by default (`beebmx.storage.cache.content` and `beebmx.storage.cache.index`).
- Added the files of the content disk: files uploaded to the site are stored in the folder of their page in the disk, and `$file->url()` points to it when it has a URL and the file is public (the `file::url` component of Kirby). Their size and date come from the disk, and their bytes are only downloaded to the `media` folder when Kirby needs them, for their dimensions, their thumbnails (the `thumb` component of Kirby) or their media URL.
- Added the hooks that do in the disks what Kirby does in its folders when files are uploaded, replaced, renamed or deleted, when pages are sorted, published, unpublished, renamed, moved, duplicated or deleted, and when the credentials of users change or users are deleted. The files Kirby writes locally for a moment (uploads and credentials) are removed once they are in the disk.
- Added the `storage` field, which lists, searches, paginates, uploads and deletes the files of a folder of any disk in the Panel. Without a `path` it lists the folder of its model and works like the `filelist` field, with the files of the page; with a `path` (after the prefix) it lists that folder of the disk. It never lists the content files of Kirby, and checks the permissions, accepted types, limits and names of the uploads before storing them.
- Added the license of Kirby to the private disk: the `.license` file is read from the disk, and stored there when the license is activated, reissued or removed, so sites keep their license after a deploy.
- Added the sessions of Kirby to the private disk (the `session::store` component of Kirby), so users stay logged in after a deploy and on every server that shares the disk.
- Added the `storage:sync` command to upload the files and the content of existing sites (their `content` folder and private roots) to their disks, or only one of them with `--files` or `--content`. With `--from` and `--to` it copies the roots from a disk to where the config keeps them now, to Kirby's folders or to another disk, after a root changed its disk. The `beebmx.storage.sync` option sets the default `from` and `to` disks. The files Kirby ignores, like `.DS_Store` and `.gitignore`, and the failed logins of the accounts (`.logins`) are never copied.
- Added the `storage:refresh` command to replace the revision of the content and the accounts in their disks, so every server reads them again after their files were changed without Kirby.
- Added `Storage::fake()` and `Storage::persistentFake()` with the `assertExists()`, `assertMissing()`, `assertCount()` and `assertDirectoryEmpty()` assertions for testing.
