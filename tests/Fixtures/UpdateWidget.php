<?php

namespace TeamNiftyGmbH\NuxbeCliManifest\Tests\Fixtures;

use FluxErp\Actions\FluxAction;

class UpdateWidget extends FluxAction
{
    protected array $rules = [
        'id' => 'required|integer',
    ];

    public static function models(): array
    {
        return ['App\\Models\\Widget'];
    }

    public function performAction(): bool
    {
        if (array_key_exists('name', $this->data)) {
            throw new \RuntimeException('name must not reach the action');
        }

        return true;
    }
}
