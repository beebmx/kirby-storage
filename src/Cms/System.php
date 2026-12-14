<?php

namespace Beebmx\KirbyStorage\Cms;

use Kirby\Cms\System as KirbySystem;

class System extends KirbySystem
{
    public function license(): License
    {
        if ($this->license instanceof License === false) {
            $this->license = License::read();
            $this->license->reissue();
        }

        return $this->license;
    }

    public function register(?string $license = null, ?string $email = null): bool
    {
        $this->license = (new License(
            code: $license,
            domain: $this->indexUrl(),
            email: $email,
        ))->register();

        return true;
    }
}
