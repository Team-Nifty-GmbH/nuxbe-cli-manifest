<?php

namespace TeamNiftyGmbH\NuxbeCliManifest\Tests\Fixtures;

use FluxErp\Actions\FluxAction;

class CreateWidget extends FluxAction
{
    public static bool $executed = false;

    protected array $rules = [
        'name' => 'required|string|max:50',
        'quantity' => 'integer|min:1',
    ];

    public static function models(): array
    {
        return ['App\\Models\\Widget'];
    }

    public function performAction(): array
    {
        static::$executed = true;

        return ['id' => 1, 'name' => $this->getData('name')];
    }
}
