<?php

namespace TeamNiftyGmbH\NuxbeCliManifest\Tests\Fixtures\Custom;

use TeamNiftyGmbH\NuxbeCliManifest\Tests\Fixtures\UpdateWidget as BaseUpdateWidget;

class UpdateWidget extends BaseUpdateWidget
{
    protected array $rules = [
        'id' => 'required|integer',
        'color' => 'required|string',
    ];
}
