<?php

namespace TeamNiftyGmbH\NuxbeCliManifest\Tests\Fixtures;

use Closure;
use Illuminate\Http\Request;

class PassThrough
{
    public function handle(Request $request, Closure $next, mixed ...$arguments): mixed
    {
        return $next($request);
    }
}
