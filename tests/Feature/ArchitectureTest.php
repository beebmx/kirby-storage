<?php

arch()->preset()->php();

arch()->preset()->security();

arch('globals')
    ->expect(['dd', 'dump', 'ray', 'var_dump'])
    ->not->toBeUsed();

arch('facades')
    ->expect('Beebmx\KirbyStorage\Facades')
    ->toOnlyBeUsedIn('Beebmx\KirbyStorage');
