<?php

namespace TeamNiftyGmbH\NuxbeCliManifest\Tests\Fixtures;

use FluxErp\Actions\FluxAction;
use RuntimeException;
use Throwable;

class FailWidget extends FluxAction
{
    public static ?Throwable $throwable = null;

    public static function models(): array
    {
        return [];
    }

    public function performAction(): mixed
    {
        throw static::$throwable ?? new RuntimeException('widget unreachable');
    }
}
