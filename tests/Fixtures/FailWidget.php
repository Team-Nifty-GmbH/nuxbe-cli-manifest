<?php

namespace TeamNiftyGmbH\NuxbeCliManifest\Tests\Fixtures;

use FluxErp\Actions\FluxAction;
use RuntimeException;

class FailWidget extends FluxAction
{
    public static function models(): array
    {
        return [];
    }

    public function performAction(): mixed
    {
        throw new RuntimeException('widget unreachable');
    }
}
