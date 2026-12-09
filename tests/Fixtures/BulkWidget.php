<?php

namespace TeamNiftyGmbH\NuxbeCliManifest\Tests\Fixtures;

use FluxErp\Actions\FluxAction;
use FluxErp\Contracts\SupportsBulkExecution;

class BulkWidget extends FluxAction implements SupportsBulkExecution
{
    protected array $rules = [
        'name' => 'required|string',
    ];

    public static function models(): array
    {
        return [];
    }

    public function performAction(): string
    {
        return $this->getData('name');
    }
}
