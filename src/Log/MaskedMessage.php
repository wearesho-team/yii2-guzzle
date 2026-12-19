<?php

declare(strict_types=1);

namespace Wearesho\Yii\Guzzle\Log;

use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message;

/** @internal */
final class MaskedMessage
{
    public static function request(Message\RequestInterface $request, array $rules): Message\RequestInterface
    {
        if (isset($rules['query'])) {
            $uri = $request->getUri();
            $target = explode('?', $request->getRequestTarget(), 2);
            $request = $request->withUri(
                $uri->withQuery(self::parameters($uri->getQuery(), $rules['query'])),
                true,
            );
            if (isset($target[1])) {
                $request = $request->withRequestTarget(
                    $target[0] . '?' . self::parameters($target[1], $rules['query']),
                );
            }
        }

        return self::copy($request, $rules);
    }

    public static function response(Message\ResponseInterface $response, array $rules): Message\ResponseInterface
    {
        return self::copy($response, $rules);
    }

    /**
     * @template T of Message\MessageInterface
     * @param T $message
     * @return T
     */
    private static function copy(Message\MessageInterface $message, array $rules): Message\MessageInterface
    {
        $body = self::body($message, $rules);

        foreach ($message->getHeaders() as $name => $values) {
            if (in_array(strtolower($name), $rules['headers'] ?? [], true)) {
                $message = $message->withHeader($name, array_fill(0, count($values), FieldMask::PLACEHOLDER));
            }
        }

        return $message->withBody(Utils::streamFor($body));
    }

    private static function body(Message\MessageInterface $message, array $rules): string
    {
        try {
            $stream = $message->getBody();
            if ($stream->getSize() === 0) {
                return '';
            }
            if (!$stream->isSeekable() || !$stream->isReadable()) {
                return FieldMask::PLACEHOLDER;
            }

            $position = $stream->tell();
            try {
                $stream->rewind();
                $body = $stream->getContents();
            } finally {
                $stream->seek($position);
            }

            $mediaType = strtolower(trim(explode(';', $message->getHeaderLine('Content-Type'), 2)[0]));
            foreach ($rules['callback'] ?? [] as $callback) {
                $body = $callback($body, $mediaType);
                if (!is_string($body)) {
                    return FieldMask::PLACEHOLDER;
                }
            }

            if ($body === '') {
                return '';
            }
            if (isset($rules['form'], $rules['json'])) {
                if ($mediaType === 'application/x-www-form-urlencoded') {
                    return self::form($body, $rules['form']);
                }
                if ($mediaType !== 'application/json' && !str_ends_with($mediaType, '+json')) {
                    return FieldMask::PLACEHOLDER;
                }
            }
            if (isset($rules['json'])) {
                return JsonFieldMask::apply($body, $rules['json']);
            }
            if (isset($rules['form'])) {
                return self::form($body, $rules['form']);
            }
            return $body;
        } catch (\Throwable) {
            return FieldMask::PLACEHOLDER;
        }
    }

    private static function form(string $body, array $names): string
    {
        if (preg_match('/%(?![\da-fA-F]{2})/', $body)) {
            return FieldMask::PLACEHOLDER;
        }
        return self::parameters($body, $names);
    }

    private static function parameters(string $value, array $names): string
    {
        $parts = explode('&', $value);
        foreach ($parts as &$part) {
            [$name] = explode('=', $part, 2);
            if (in_array(urldecode($name), $names, true)) {
                $part = $name . '=' . rawurlencode(FieldMask::PLACEHOLDER);
            }
        }

        return implode('&', $parts);
    }
}
