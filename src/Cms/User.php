<?php

namespace Beebmx\KirbyStorage\Cms;

use Beebmx\KirbyStorage\Content\Credentials;
use Beebmx\KirbyStorage\Content\Index;
use Beebmx\KirbyStorage\Content\Inventory;
use Kirby\Cms\Inventory as KirbyInventory;
use Kirby\Cms\User as KirbyUser;
use Kirby\Data\Json;
use Throwable;

/**
 * A user of Kirby whose folder only lives in the private disk:
 * its credentials, secrets and files are read from the disk
 */
class User extends KirbyUser
{
    public function inventory(): KirbyInventory
    {
        if ($this->inventory !== null) {
            return $this->inventory;
        }

        if (($index = $this->diskIndex()) === null) {
            return parent::inventory();
        }

        return $this->inventory = Inventory::in($index, $this->root(), $this->kirby());
    }

    public function passwordTimestamp(): ?int
    {
        if (is_file($this->secretsFile()) || ($index = $this->diskIndex()) === null) {
            return parent::passwordTimestamp();
        }

        return $index->file($index->pathOf($this->secretsFile()))['modified'] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    protected function readCredentials(): array
    {
        if (is_file($this->root().'/index.php') || ($index = $this->diskIndex()) === null) {
            return parent::readCredentials();
        }

        return Credentials::decode($index->read($index->pathOf($this->root().'/index.php')));
    }

    /**
     * @return array<string, mixed>
     */
    protected function readSecrets(): array
    {
        if (is_file($this->secretsFile()) || ($index = $this->diskIndex()) === null) {
            return parent::readSecrets();
        }

        return static::secrets($index->read($index->pathOf($this->secretsFile()), cache: false));
    }

    /**
     * Reads the secrets of a user from the contents of their `.htpasswd` file, as Kirby does
     *
     * @return array<string, mixed>
     */
    public static function secrets(?string $contents): array
    {
        if ($contents === null) {
            return [];
        }

        $lines = explode("\n", $contents);
        $secrets = [];

        if (isset($lines[1]) === true) {
            try {
                $secrets = Json::decode($lines[1]);
            } catch (Throwable) {
                $secrets = [];
            }
        }

        $secrets['password'] = $lines[0];

        if ($secrets['password'] === '') {
            unset($secrets['password']);
        }

        return $secrets;
    }

    protected function diskIndex(): ?Index
    {
        return Index::of('accounts', $this->kirby());
    }
}
