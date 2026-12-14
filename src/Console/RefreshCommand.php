<?php

namespace Beebmx\KirbyStorage\Console;

use Beebmx\KirbyStorage\Content\Index;
use Beebmx\KirbyStorage\Path;
use Kirby\CLI\CLI;

class RefreshCommand
{
    public function __invoke(CLI $cli): void
    {
        $kirby = $cli->kirby();
        $found = $refreshed = 0;

        foreach (['content', 'accounts'] as $root) {
            if (($index = Index::of($root, $kirby)) === null) {
                continue;
            }

            $found++;
            $place = ucfirst($root).': "'.($index->disk()->name() ?? 'unnamed').'" disk ('.Path::root($root, $kirby).')';

            if ($index->refresh() === false) {
                $cli->error($place.' can\'t be refreshed: its revision can\'t be written, like in a read-only disk.');

                continue;
            }

            $cli->out($place);
            $refreshed++;
        }

        if ($found === 0) {
            $cli->info('Nothing to refresh: Kirby keeps the content and the accounts in its own folders.');
        } elseif ($refreshed > 0) {
            $cli->success('Refreshed '.$refreshed.' '.($refreshed === 1 ? 'root' : 'roots').': every server reads the disk again.');
        }
    }
}
