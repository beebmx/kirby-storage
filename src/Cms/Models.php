<?php

namespace Beebmx\KirbyStorage\Cms;

use Beebmx\KirbyStorage\Config;
use Closure;
use Kirby\Cms\App;
use ReflectionClass;

class Models
{
    public static function register(App $kirby): void
    {
        $state = Closure::bind(fn () => ['site' => $this->site, 'users' => $this->users, 'system' => $this->system], $kirby, App::class)();

        if ($state['site'] === null && Config::storageOf('content', $kirby) !== null) {
            $kirby->setSite(new Site([
                'errorPageId' => $kirby->option('error', 'error'),
                'homePageId' => $kirby->option('home', 'home'),
                'url' => $kirby->url('index'),
            ]));
        }

        if ($state['users'] === null && is_string($root = $kirby->root('accounts')) && Config::storageOf('accounts', $kirby) !== null) {
            $users = Users::load($root);
            Closure::bind(fn () => $this->users = $users, $kirby, App::class)();
        }

        if ($state['system'] === null && Config::storageOf('license', $kirby) !== null) {
            $system = new ReflectionClass(System::class)->newLazyGhost(fn (System $system) => $system->__construct($kirby));
            Closure::bind(fn () => $this->system = $system, $kirby, App::class)();
        }
    }
}
