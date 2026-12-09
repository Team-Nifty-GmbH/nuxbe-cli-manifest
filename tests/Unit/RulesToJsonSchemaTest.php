<?php

use FluxErp\Rules\ExistsWithForeign;
use FluxErp\Rules\ModelExists;
use FluxErp\Rules\Numeric;
use Illuminate\Validation\Rule;
use TeamNiftyGmbH\NuxbeCliManifest\RulesToJsonSchema;
use TeamNiftyGmbH\NuxbeCliManifest\Tests\Fixtures\Gadget;
use TeamNiftyGmbH\NuxbeCliManifest\Tests\Fixtures\Size;

function schema(array $rules): array
{
    return json_decode(json_encode(RulesToJsonSchema::convert($rules)), true);
}

test('empty rules give an empty object schema that encodes properties as an object', function (): void {
    expect(json_encode(RulesToJsonSchema::convert([])))->toBe('{"type":"object","properties":{}}');
});

test('scalar types and formats', function (): void {
    expect(schema([
        'title' => 'string',
        'count' => 'integer',
        'price' => 'numeric',
        'rate' => 'decimal:0,2',
        'is_active' => 'boolean',
        'tags' => 'array',
        'starts_on' => 'date',
        'starts_at' => 'date_format:Y-m-d H:i:s',
        'day' => 'date_format:Y-m-d',
        'email' => 'email',
        'uuid' => 'uuid',
        'website' => 'url',
        'payload' => 'json',
        'anything' => 'nullable',
    ])['properties'])->toBe([
        'title' => ['type' => 'string'],
        'count' => ['type' => 'integer'],
        'price' => ['type' => 'number'],
        'rate' => ['type' => 'number'],
        'is_active' => ['type' => 'boolean'],
        'tags' => ['type' => 'array'],
        'starts_on' => ['format' => 'date', 'type' => 'string'],
        'starts_at' => ['format' => 'date-time', 'type' => 'string'],
        'day' => ['format' => 'date', 'type' => 'string'],
        'email' => ['format' => 'email', 'type' => 'string'],
        'uuid' => ['format' => 'uuid', 'type' => 'string'],
        'website' => ['format' => 'uri', 'type' => 'string'],
        'payload' => ['type' => 'string'],
        'anything' => [],
    ]);
});

test('nullable adds null to the type', function (): void {
    expect(schema(['note' => 'string|nullable'])['properties']['note'])
        ->toBe(['type' => ['string', 'null']]);
});

test('only plain required lands in the required list', function (): void {
    $schema = schema([
        'id' => ['required', 'integer'],
        'name' => 'sometimes|required|string',
        'other_id' => 'required_with:other_type|integer',
        'other_type' => 'required_if:kind,linked|string',
    ]);

    expect($schema['required'])->toBe(['id'])
        ->and($schema['properties']['other_id'])->toBe(['type' => 'integer', 'x-required-if' => 'required_with:other_type'])
        ->and($schema['properties']['other_type']['x-required-if'])->toBe('required_if:kind,linked');
});

test('required is omitted when nothing is required', function (): void {
    expect(schema(['name' => 'string']))->not->toHaveKey('required');
});

test('min max size and between map by type', function (): void {
    expect(schema([
        'count' => 'integer|min:1|max:10',
        'amount' => 'numeric|between:0,99.5',
        'name' => 'string|max:255',
        'code' => 'string|size:4',
        'items' => 'array|min:1',
        'untyped' => 'max:5',
    ])['properties'])->toBe([
        'count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10],
        'amount' => ['type' => 'number', 'minimum' => 0, 'maximum' => 99.5],
        'name' => ['type' => 'string', 'maxLength' => 255],
        'code' => ['type' => 'string', 'minLength' => 4, 'maxLength' => 4],
        'items' => ['type' => 'array', 'minItems' => 1],
        'untyped' => [],
    ]);
});

test('in rules become enums', function (): void {
    expect(schema([
        'status' => 'string|in:open,closed',
        'level' => ['integer', 'in:1,2,3'],
        'color' => ['string', Rule::in(['red', 'green'])],
        'size' => ['string', Rule::enum(Size::class)],
        'small_size' => [Rule::enum(Size::class)->only([Size::Small])],
    ])['properties'])->toBe([
        'status' => ['enum' => ['open', 'closed'], 'type' => 'string'],
        'level' => ['enum' => [1, 2, 3], 'type' => 'integer'],
        'color' => ['enum' => ['red', 'green'], 'type' => 'string'],
        'size' => ['enum' => ['small', 'medium', 'large'], 'type' => 'string'],
        'small_size' => ['enum' => ['small']],
    ]);
});

test('model references become integers with x-model', function (): void {
    expect(schema([
        'gadget_id' => [new ModelExists(Gadget::class)],
        'gadget_code' => ['string', new ModelExists(Gadget::class)],
        'parent_id' => [new ExistsWithForeign('tenant_id', 'gadgets')],
        'owner_id' => 'exists:users,id',
        'part_id' => [Rule::exists('spare_parts', 'id')],
    ])['properties'])->toBe([
        'gadget_id' => ['x-model' => 'Gadget', 'type' => 'integer'],
        'gadget_code' => ['x-model' => 'Gadget', 'type' => 'string'],
        'parent_id' => ['x-model' => 'Gadget', 'type' => 'integer'],
        'owner_id' => ['x-model' => 'User', 'type' => 'integer'],
        'part_id' => ['x-model' => 'SparePart', 'type' => 'integer'],
    ]);
});

test('numeric rule object reads its bounds', function (): void {
    expect(schema(['amount' => [new Numeric(0, 100)]])['properties']['amount'])
        ->toBe(['type' => 'number', 'minimum' => 0, 'maximum' => 100]);
});

test('closures and unknown rule objects are ignored', function (): void {
    expect(schema([
        'name' => ['string', fn ($attribute, $value, $fail) => null, new stdClass],
    ])['properties']['name'])->toBe(['type' => 'string']);
});

test('wildcard keys become array items', function (): void {
    expect(schema([
        'tags' => 'array',
        'tags.*' => 'string|max:20',
    ])['properties']['tags'])->toBe([
        'type' => 'array',
        'items' => ['type' => 'string', 'maxLength' => 20],
    ]);
});

test('wildcard with property becomes array of objects', function (): void {
    expect(schema([
        'positions' => 'required|array',
        'positions.*.amount' => 'required|numeric',
        'positions.*.note' => 'string|nullable',
    ]))->toBe([
        'type' => 'object',
        'properties' => [
            'positions' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'amount' => ['type' => 'number'],
                        'note' => ['type' => ['string', 'null']],
                    ],
                    'required' => ['amount'],
                ],
            ],
        ],
        'required' => ['positions'],
    ]);
});

test('child rules before the parent still merge', function (): void {
    expect(schema([
        'lines.*.qty' => 'integer',
        'lines' => 'nullable|array',
    ])['properties']['lines'])->toBe([
        'type' => ['array', 'null'],
        'items' => ['type' => 'object', 'properties' => ['qty' => ['type' => 'integer']]],
    ]);
});

test('dotted keys without wildcard become nested objects', function (): void {
    expect(schema([
        'address' => 'array',
        'address.city' => 'required|string',
        'meta.source' => 'string',
    ])['properties'])->toBe([
        'address' => [
            'type' => 'object',
            'properties' => ['city' => ['type' => 'string']],
            'required' => ['city'],
        ],
        'meta' => [
            'type' => 'object',
            'properties' => ['source' => ['type' => 'string']],
        ],
    ]);
});

test('wildcard without rules encodes items as an object', function (): void {
    expect(json_encode(RulesToJsonSchema::convert(['ids' => 'array', 'ids.*' => 'nullable'])))
        ->toBe('{"type":"object","properties":{"ids":{"type":"array","items":{}}}}');
});

test('a required if closure is not called and becomes a hint', function (): void {
    $called = false;

    $schema = schema([
        'reason' => ['string', Rule::requiredIf(function () use (&$called) {
            $called = true;

            return true;
        })],
        'note' => ['string', Rule::excludeIf(function () use (&$called) {
            $called = true;

            return true;
        })],
        'code' => ['string', Rule::requiredIf(true)],
    ]);

    expect($called)->toBeFalse()
        ->and($schema['properties']['reason'])->toBe(['type' => 'string', 'x-required-if' => 'required_if'])
        ->and($schema['properties']['note'])->toBe(['type' => 'string'])
        ->and($schema['required'])->toBe(['code']);
});

test('a nullable enum allows null', function (): void {
    expect(schema(['size' => ['nullable', 'string', Rule::enum(Size::class)]])['properties']['size'])
        ->toBe(['enum' => ['small', 'medium', 'large', null], 'type' => ['string', 'null']]);
});

test('a time only date format keeps the format as a hint', function (): void {
    expect(schema(['opens_at' => 'date_format:H:i'])['properties']['opens_at'])
        ->toBe(['x-format' => 'H:i', 'type' => 'string']);
});

test('iso, rfc and unix timestamp date formats are date-time', function (string $format): void {
    expect(schema(['at' => 'date_format:'.$format])['properties']['at'])
        ->toBe(['format' => 'date-time', 'type' => 'string']);
})->with(['c', 'r', 'U']);
