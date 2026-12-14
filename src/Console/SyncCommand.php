<?php

namespace Beebmx\KirbyStorage\Console;

use Beebmx\KirbyStorage\Config;
use Beebmx\KirbyStorage\Filesystem;
use Beebmx\KirbyStorage\Mirror;
use Beebmx\KirbyStorage\Path;
use InvalidArgumentException;
use Kirby\CLI\CLI;

class SyncCommand
{
    public function __invoke(CLI $cli): void
    {
        $kirby = $cli->kirby();
        // without --files or --content, both are synced
        $files = (bool) $cli->arg('files');
        $content = (bool) $cli->arg('content');

        if ($files === $content) {
            $files = $content = true;
        }

        $force = (bool) $cli->arg('force');
        $verbose = (bool) $cli->arg('verbose');
        // the options of the command change the defaults of the config
        $from = $this->disk($cli->arg('from')) ?? Config::sync('from', $kirby);
        $to = $this->disk($cli->arg('to')) ?? Config::sync('to', $kirby);
        $mirror = new Mirror($kirby);

        if ($from !== null && $from === $to) {
            $cli->error('Nothing to sync: --from and --to are the same disk ("'.$from.'").');

            return;
        }

        try {
            $transfers = $mirror->transfers($from, $to);
        } catch (InvalidArgumentException $e) {
            $cli->error($e->getMessage());

            return;
        }

        if ($transfers === []) {
            $cli->info($from === null && $to === null
                ? 'Nothing to sync: Kirby keeps the content and the private roots in its own folders.'
                : 'Nothing to sync: every root is already there.');

            return;
        }

        foreach ($transfers as $root => [$source, $target]) {
            $cli->out(ucfirst($root).': '.$this->place($source).' → '.$this->place($target).' ('.Path::root($root, $kirby).')');
        }

        $stats = $mirror->sync(
            from: $from,
            to: $to,
            files: $files,
            content: $content,
            force: $force,
            progress: function (string $type, string $path, bool $stored) use ($cli, $verbose) {
                if ($verbose && $stored) {
                    $cli->out('  '.$type.': '.$path);
                }
            },
        );

        $cli->br();
        $this->summary($cli, $stats);
    }

    protected function disk(mixed $name): ?string
    {
        return is_string($name) && $name !== '' ? $name : null;
    }

    protected function place(?Filesystem $disk): string
    {
        return $disk === null ? 'Kirby\'s folder' : '"'.($disk->name() ?? 'unnamed').'" disk';
    }

    /**
     * @param  array{files: int, content: int, skipped: int}  $stats
     */
    protected function summary(CLI $cli, array $stats): void
    {
        $uploaded = $stats['files'] + $stats['content'];

        if ($uploaded === 0 && $stats['skipped'] === 0) {
            $cli->info('Nothing to sync: there are no files to copy.');

            return;
        }

        if ($uploaded === 0) {
            $cli->info(sprintf('Nothing to sync: %s already there.', $this->count($stats['skipped'], 'file is', 'files are')));

            return;
        }

        $cli->success(sprintf(
            'Synced %s and %s%s.',
            $this->count($stats['files'], 'file', 'files'),
            $this->count($stats['content'], 'content file', 'content files'),
            $stats['skipped'] > 0 ? ' ('.$stats['skipped'].' already there)' : '',
        ));
    }

    protected function count(int $count, string $singular, string $plural): string
    {
        return $count.' '.($count === 1 ? $singular : $plural);
    }
}
