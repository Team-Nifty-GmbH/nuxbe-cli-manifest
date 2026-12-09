<?php

namespace TeamNiftyGmbH\NuxbeCliManifest\Tests\Fixtures;

use FluxErp\Actions\FluxAction;

class DeleteWidget extends FluxAction
{
    public static function models(): array
    {
        return ['App\\Models\\Widget'];
    }

    public function performAction(): bool
    {
        return true;
    }
}
