<?php

namespace TeamNiftyGmbH\NuxbeCliManifest;

use BackedEnum;
use FluxErp\Rules\ExistsWithForeign;
use FluxErp\Rules\ModelExists;
use FluxErp\Rules\Numeric;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\Rules\RequiredIf;
use ReflectionProperty;
use Stringable;
use Throwable;
use UnitEnum;

/**
 * Converts a Laravel validation rules array (dotted keys allowed) into a JSON Schema object.
 * Rules it does not understand (closures, custom rule objects) are ignored.
 */
class RulesToJsonSchema
{
    public static function convert(array $rules): array
    {
        $root = ['type' => 'object', 'properties' => []];

        foreach ($rules as $key => $rule) {
            $parsed = static::parse($rule);
            static::place($root, explode('.', (string) $key), $parsed['schema'], $parsed['required']);
        }

        $root = static::finish($root);
        $root['properties'] = $root['properties'] ?: (object) [];

        return $root;
    }

    /**
     * @return array{schema: array, required: bool}
     */
    protected static function parse(mixed $rule): array
    {
        $flags = [];
        $limits = [];
        $schema = [];
        $requiredIf = [];

        $items = is_string($rule) ? explode('|', $rule) : (is_array($rule) ? $rule : [$rule]);

        foreach ($items as $item) {
            if (is_string($item)) {
                foreach (explode('|', $item) as $part) {
                    static::parseString($part, $flags, $limits, $schema, $requiredIf);
                }

                continue;
            }

            if (! is_object($item)) {
                continue;
            }

            try {
                static::parseObject($item, $flags, $limits, $schema, $requiredIf);
            } catch (Throwable) {
                // A rule object we cannot read is no reason to drop the whole action
            }
        }

        $type = match (true) {
            isset($flags['integer']) => 'integer',
            isset($flags['number']) => 'number',
            isset($flags['boolean']) => 'boolean',
            isset($flags['array']) => 'array',
            isset($flags['string']) => 'string',
            isset($flags['model']) => 'integer',
            default => null,
        };

        if ($type) {
            $schema['type'] = isset($flags['nullable']) ? [$type, 'null'] : $type;
        }

        if ($type !== 'string') {
            unset($schema['format']);
        }

        if (isset($schema['enum']) && in_array($type, ['integer', 'number'], true)) {
            $schema['enum'] = array_map(
                fn ($value) => is_numeric($value) ? $value + 0 : $value,
                $schema['enum']
            );
        }

        [$minKey, $maxKey] = match ($type) {
            'integer', 'number' => ['minimum', 'maximum'],
            'array' => ['minItems', 'maxItems'],
            'string' => ['minLength', 'maxLength'],
            default => [null, null],
        };

        if ($minKey && isset($limits['min']) && is_numeric($limits['min'])) {
            $schema[$minKey] = $limits['min'] + 0;
        }

        if ($maxKey && isset($limits['max']) && is_numeric($limits['max'])) {
            $schema[$maxKey] = $limits['max'] + 0;
        }

        if (isset($schema['enum'], $flags['nullable']) && ! in_array(null, $schema['enum'], true)) {
            $schema['enum'][] = null;
        }

        if ($requiredIf) {
            $schema['x-required-if'] = implode('|', $requiredIf);
        }

        return [
            'schema' => $schema,
            'required' => isset($flags['required']) && ! isset($flags['sometimes']),
        ];
    }

    protected static function parseString(string $rule, array &$flags, array &$limits, array &$schema, array &$requiredIf): void
    {
        [$name, $params] = array_pad(explode(':', trim($rule), 2), 2, null);
        $name = strtolower($name);

        switch ($name) {
            case 'required':
            case 'nullable':
            case 'sometimes':
            case 'string':
            case 'integer':
            case 'array':
            case 'boolean':
                $flags[$name] = true;
                break;
            case 'int':
                $flags['integer'] = true;
                break;
            case 'bool':
                $flags['boolean'] = true;
                break;
            case 'list':
                $flags['array'] = true;
                break;
            case 'numeric':
            case 'decimal':
                $flags['number'] = true;
                break;
            case 'date':
                $flags['string'] = true;
                $schema['format'] ??= 'date';
                break;
            case 'date_format':
                $flags['string'] = true;
                $hasDate = preg_match('/[dDjzmMnFYyocrU]/', (string) $params) === 1;
                $hasTime = preg_match('/[gGhHis]/', (string) $params) === 1;

                if (preg_match('/[crU]/', (string) $params) === 1) {
                    // ISO 8601, RFC 2822 and Unix timestamps carry date and time
                    $schema['format'] = 'date-time';
                } elseif ($hasDate) {
                    $schema['format'] = $hasTime ? 'date-time' : 'date';
                } else {
                    // A time of day alone has no JSON Schema format
                    $schema['x-format'] = $params;
                }
                break;
            case 'email':
            case 'uuid':
                $flags['string'] = true;
                $schema['format'] = $name;
                break;
            case 'url':
                $flags['string'] = true;
                $schema['format'] = 'uri';
                break;
            case 'json':
                $flags['string'] = true;
                break;
            case 'in':
                $schema['enum'] = str_getcsv((string) $params, escape: '');
                break;
            case 'min':
            case 'max':
                $limits[$name] = $params;
                break;
            case 'size':
                $limits['min'] = $limits['max'] = $params;
                break;
            case 'between':
                [$limits['min'], $limits['max']] = array_pad(explode(',', (string) $params, 2), 2, null);
                break;
            case 'exists':
                $flags['model'] = true;
                $table = Str::afterLast(explode(',', (string) $params)[0], '.');
                $schema['x-model'] ??= Str::studly(Str::singular($table));
                break;
            default:
                if (str_starts_with($name, 'required_')) {
                    $requiredIf[] = trim($rule);
                }
        }
    }

    protected static function parseObject(object $rule, array &$flags, array &$limits, array &$schema, array &$requiredIf): void
    {
        switch (true) {
            case $rule instanceof RequiredIf:
                // Rule::requiredIf(fn () => ...) is decided at validation time, never call it here
                $condition = static::read($rule, 'condition');

                if (is_callable($condition)) {
                    $requiredIf[] = 'required_if';
                } elseif ($condition) {
                    $flags['required'] = true;
                }
                break;
            case property_exists($rule, 'condition') && is_callable(static::read($rule, 'condition')):
                // ExcludeIf, ProhibitedIf and friends would run their closure when cast to a string
                break;
            case $rule instanceof ModelExists:
                $flags['model'] = true;
                $model = static::read($rule, 'model');
                $schema['x-model'] = class_basename($model instanceof Model ? $model : (string) $model);
                break;
            case $rule instanceof ExistsWithForeign:
                $flags['model'] = true;
                $schema['x-model'] = Str::studly(Str::singular(static::read($rule, 'table')));
                break;
            case $rule instanceof Numeric:
                $flags['number'] = true;
                $limits['min'] = static::read($rule, 'min') ?? ($limits['min'] ?? null);
                $limits['max'] = static::read($rule, 'max') ?? ($limits['max'] ?? null);
                break;
            case $rule instanceof Enum:
                $schema['enum'] = static::enumValues($rule);
                break;
            case $rule instanceof In:
                $schema['enum'] = array_values(array_map(
                    fn ($value) => $value instanceof UnitEnum ? static::caseValue($value) : $value,
                    static::read($rule, 'values')
                ));
                break;
            case $rule instanceof Stringable:
                // Rule::exists(), Rule::numeric(), Rule::date() and friends describe themselves as rule strings
                foreach (explode('|', (string) $rule) as $part) {
                    static::parseString($part, $flags, $limits, $schema, $requiredIf);
                }
        }
    }

    protected static function enumValues(Enum $rule): array
    {
        $type = static::read($rule, 'type');
        $only = static::read($rule, 'only') ?? [];
        $except = static::read($rule, 'except') ?? [];

        $cases = $only ?: array_filter($type::cases(), fn ($case) => ! in_array($case, $except, true));

        return array_values(array_map(static::caseValue(...), $cases));
    }

    protected static function caseValue(mixed $case): mixed
    {
        return match (true) {
            $case instanceof BackedEnum, is_object($case) && property_exists($case, 'value') => $case->value,
            $case instanceof UnitEnum => $case->name,
            default => $case,
        };
    }

    protected static function read(object $object, string $property): mixed
    {
        return (new ReflectionProperty($object, $property))->getValue($object);
    }

    protected static function place(array &$node, array $segments, array $schema, bool $required): void
    {
        $segment = array_shift($segments);
        $isLast = $segments === [];

        if ($segment === '*') {
            $node['type'] ??= 'array';
            $node['items'] ??= [];
            $child = &$node['items'];
        } else {
            $node['type'] ??= 'object';
            $node['properties'][$segment] ??= [];
            $child = &$node['properties'][$segment];

            if ($isLast && $required) {
                $node['required'][] = $segment;
            }
        }

        if ($isLast) {
            $child = array_merge($child, $schema);

            return;
        }

        static::place($child, $segments, $schema, $required);
    }

    protected static function finish(array $node): array
    {
        if (isset($node['properties'])) {
            // Laravel treats an associative array as "array", in JSON it is an object
            $node['type'] = is_array($node['type'] ?? null)
                ? array_map(fn ($type) => $type === 'array' ? 'object' : $type, $node['type'])
                : 'object';
            unset($node['minItems'], $node['maxItems']);

            $node['properties'] = array_map(static::finishChild(...), $node['properties']);
        }

        if (isset($node['items'])) {
            $node['items'] = static::finishChild($node['items']);
        }

        if (isset($node['required'])) {
            $node['required'] = array_values(array_unique($node['required']));
        }

        return $node;
    }

    /**
     * An empty schema has to stay a JSON object, json_encode turns an empty array into [].
     */
    protected static function finishChild(array $node): array|object
    {
        return static::finish($node) ?: (object) [];
    }
}
