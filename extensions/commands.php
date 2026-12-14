<?php

use Beebmx\KirbyStorage\Console\RefreshCommand;
use Beebmx\KirbyStorage\Console\SyncCommand;

return [
    'storage:refresh' => [
        'description' => 'Replaces the revision of the content and the accounts in their disks, so every server reads them again',
        'args' => [],
        'command' => new RefreshCommand,
    ],
    'storage:sync' => [
        'description' => 'Copies the files and the content of the site and the private roots from Kirby\'s folders to their disks, or from a disk to another place',
        'args' => [
            'from' => [
                'longPrefix' => 'from',
                'description' => 'Copy from this disk, instead of Kirby\'s folders',
            ],
            'to' => [
                'longPrefix' => 'to',
                'description' => 'Copy to this disk, instead of where the config keeps every root',
            ],
            'files' => [
                'longPrefix' => 'files',
                'description' => 'Only copy the files',
                'noValue' => true,
            ],
            'content' => [
                'prefix' => 'c',
                'longPrefix' => 'content',
                'description' => 'Only copy the content',
                'noValue' => true,
            ],
            'force' => [
                'prefix' => 'f',
                'longPrefix' => 'force',
                'description' => 'Copy everything again, even when it is already there',
                'noValue' => true,
            ],
            'verbose' => [
                'prefix' => 'v',
                'longPrefix' => 'verbose',
                'description' => 'List every copied file',
                'noValue' => true,
            ],
        ],
        'command' => new SyncCommand,
    ],
];
