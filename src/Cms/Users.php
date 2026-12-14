<?php

namespace Beebmx\KirbyStorage\Cms;

use Beebmx\KirbyStorage\Content\Credentials;
use Beebmx\KirbyStorage\Content\Index;
use Beebmx\KirbyStorage\Content\Inventory;
use Kirby\Cms\App;
use Kirby\Cms\User as KirbyUser;
use Kirby\Cms\Users as KirbyUsers;
use Kirby\Filesystem\Dir;
use Kirby\Guards\UserValidators;
use Kirby\Toolkit\V;

class Users extends KirbyUsers
{
    public function initialize(): void
    {
        if ($this->initialized === true) {
            return;
        }

        if (($index = $this->diskIndex()) === null || $this->root === null) {
            parent::initialize();

            return;
        }

        $existing = $this->data;
        $this->data = [];

        $entries = $index->entries($index->pathOf($this->root));
        $names = array_diff(array_keys($entries), Dir::$ignore);
        natsort($names);

        foreach ($names as $name) {
            if ($entries[$name] === null) {
                $this->data[(string) $name] = null;
            }
        }

        $this->data = [...$this->data, ...$existing];
        $this->initialized = true;
    }

    protected function hydrateElement(string $key): ?KirbyUser
    {
        if (($index = $this->diskIndex()) === null || $this->root === null) {
            return parent::hydrateElement($key);
        }

        if ($key === '' || V::match($key, UserValidators::ID_PATTERN) !== true) {
            return null;
        }

        $root = $this->root.'/'.$key;
        $path = $index->pathOf($root);

        if ($index->isDirectory($path) === false) {
            return null;
        }

        $credentials = Credentials::decode($index->read($path.'/index.php'));
        $role = $credentials['role'] ?? null;

        $props = [
            'id' => $key,
            'model' => $role,
            'credentials' => $credentials,
            'files' => Inventory::in($index, $root, App::instance())->files(),
        ] + $this->inject;

        // the models of the site read their password from the disk
        // here, the users of the plugin read it when it's needed
        $user = match ($this->hasModel($role)) {
            true => KirbyUser::factory([
                ...$props,
                'password' => User::secrets($index->read($path.'/.htpasswd', cache: false))['password'] ?? null,
            ]),
            false => new User($props),
        };

        File::swapFiles($user);

        return $this->data[$key] = $user;
    }

    /**
     * Checks if the site registered a model for the role of a user
     */
    protected function hasModel(mixed $role): bool
    {
        return isset(KirbyUser::$models['default'])
            || (is_string($role) && isset(KirbyUser::$models[strtolower($role)]));
    }

    protected function diskIndex(): ?Index
    {
        return Index::of('accounts', App::instance());
    }
}
