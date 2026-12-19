<?php

declare(strict_types=1);

namespace Wearesho\Yii\Guzzle\Log;

/** @internal */
final class JsonFieldMask
{
    private const string WHITESPACE = " \t\r\n";
    private const string TOKEN = '/\G(?:"[^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+"|[{}\[\],:]|[^\s{}\[\],:"]+)/s';

    public static function apply(string $body, array $paths): string
    {
        if (!json_validate($body)) {
            throw new \UnexpectedValueException('Invalid JSON body.');
        }

        // Match tokens in validated JSON so replacements preserve every unrelated value verbatim.
        $offset = 0;
        $copiedThrough = 0;
        $output = '';
        $placeholder = json_encode(FieldMask::PLACEHOLDER, JSON_THROW_ON_ERROR);
        foreach (self::visit($body, $offset, $paths) as [$start, $end]) {
            $output .= substr($body, $copiedThrough, $start - $copiedThrough) . $placeholder;
            $copiedThrough = $end;
        }
        return $output . substr($body, $copiedThrough);
    }

    /** @return \Generator<int, array{int, int}> */
    private static function visit(string $body, int &$offset, array $paths): \Generator
    {
        $offset += strspn($body, self::WHITESPACE, $offset);
        $start = $offset;
        $token = self::token($body, $offset);
        $mask = in_array([], $paths, true);

        if ($token === '{' || $token === '[') {
            $object = $token === '{';
            $end = $object ? '}' : ']';
            $item = 0;
            $offset += strspn($body, self::WHITESPACE, $offset);
            while ($body[$offset] !== $end) {
                if ($object) {
                    $key = json_decode(self::token($body, $offset), flags: JSON_THROW_ON_ERROR);
                    $offset += strspn($body, self::WHITESPACE, $offset) + 1; // Skip the colon.
                } else {
                    $key = (string)$item++;
                }
                $children = [];
                if (!$mask) {
                    foreach ($paths as $path) {
                        if ($path[0] === $key || (!$object && $path[0] === null)) {
                            $children[] = array_slice($path, 1);
                        }
                    }
                }
                yield from self::visit($body, $offset, $children);
                $offset += strspn($body, self::WHITESPACE, $offset);
                if ($body[$offset] === ',') {
                    ++$offset;
                    $offset += strspn($body, self::WHITESPACE, $offset);
                }
            }
            ++$offset;
        }

        if ($mask) {
            yield [$start, $offset];
        }
    }

    private static function token(string $body, int &$offset): string
    {
        if (preg_match(self::TOKEN, $body, $match, 0, $offset) !== 1) {
            throw new \UnexpectedValueException('Unable to read JSON token.');
        }

        $offset += strlen($match[0]);
        return $match[0];
    }
}
