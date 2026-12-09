<?php

namespace TeamNiftyGmbH\NuxbeCliManifest\Tests\Fixtures;

use FluxErp\Actions\FluxAction;
use RuntimeException;

class BrokenRulesWidget extends FluxAction
{
    public static function models(): array
    {
        return [];
    }

    public function performAction(): bool
    {
        return true;
    }

    protected function getRulesets(): string|array
    {
        throw new RuntimeException('rules unavailable');
    }
}
