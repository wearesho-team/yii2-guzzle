<?php

declare(strict_types=1);

namespace Wearesho\Yii\Guzzle\Log;

/** @internal */
final readonly class FieldMask
{
    public const string PLACEHOLDER = '[masked]';

    private function __construct(
        public array $request,
        public array $response,
    ) {
    }

    public static function fromOption(mixed $option): self
    {
        if (!is_array($option) || array_diff(array_keys($option), ['request', 'response']) !== []) {
            throw new \InvalidArgumentException('Mask rules must be keyed by request or response.');
        }

        return new self(
            self::normalize($option, 'request', ['headers', 'query', 'form', 'json', 'callback']),
            self::normalize($option, 'response', ['headers', 'form', 'json', 'callback']),
        );
    }

    public function with(self $additions): self
    {
        return new self(
            array_merge_recursive($this->request, $additions->request),
            array_merge_recursive($this->response, $additions->response),
        );
    }

    public function isEmpty(): bool
    {
        return $this->request === [] && $this->response === [];
    }

    private static function normalize(array $option, string $side, array $allowed): array
    {
        $section = array_key_exists($side, $option) ? $option[$side] : [];
        if (!is_array($section) || array_diff(array_keys($section), $allowed) !== []) {
            throw new \InvalidArgumentException("Invalid {$side} mask rules.");
        }

        $rules = [];
        foreach ($section as $field => $list) {
            if ($field === 'callback') {
                if (!is_callable($list)) {
                    throw new \InvalidArgumentException("The {$side} mask callback must be callable.");
                }
                $rules[$field] = [\Closure::fromCallable($list)];
                continue;
            }

            if (!is_array($list) || !array_is_list($list)) {
                throw new \InvalidArgumentException("The {$side}.{$field} mask must be a list.");
            }
            foreach ($list as $name) {
                if (!is_string($name) || $name === '' || !mb_check_encoding($name, 'UTF-8')) {
                    throw new \InvalidArgumentException("Each {$side}.{$field} mask must be a non-empty UTF-8 string.");
                }
                $rules[$field][] = match ($field) {
                    'headers' => self::header($name),
                    'json' => self::path($name),
                    default => $name,
                };
            }
        }

        return $rules;
    }

    private static function header(string $name): string
    {
        if (preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/D', $name) !== 1) {
            throw new \InvalidArgumentException('Invalid header name in mask rules.');
        }

        return strtolower($name);
    }

    /** @return list<string|null> Null represents the array wildcard. */
    private static function path(string $path): array
    {
        if (!str_starts_with($path, '/') || preg_match('/~(?![012])/', $path)) {
            throw new \InvalidArgumentException('JSON mask paths must start with / and use valid ~ escapes.');
        }

        return array_map(
            static fn(string $part): ?string => $part === '*' ? null : strtr($part, [
                '~0' => '~',
                '~1' => '/',
                '~2' => '*',
            ]),
            explode('/', substr($path, 1)),
        );
    }
}
