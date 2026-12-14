<?php

use Kirby\Cms\App;

@include_once __DIR__.'/vendor/autoload.php';

App::plugin('beebmx/storage', [
    'commands' => require_once __DIR__.'/extensions/commands.php',
    'components' => require_once __DIR__.'/extensions/components.php',
    'fields' => require_once __DIR__.'/extensions/fields.php',
    'hooks' => require_once __DIR__.'/extensions/hooks.php',
    'options' => require_once __DIR__.'/extensions/options.php',
]);
