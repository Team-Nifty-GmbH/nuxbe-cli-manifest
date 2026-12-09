<?php

namespace TeamNiftyGmbH\NuxbeCliManifest\Tests\Fixtures;

use FluxErp\Actions\FluxAction;
use RuntimeException;

class PingWidget extends FluxAction
{
    protected static bool $hasPermission = false;

    public static function models(): array
    {
        return [];
    }

    public function performAction(): mixed
    {
        throw new RuntimeException('widget unreachable');
    }
}
