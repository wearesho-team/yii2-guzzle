# Yii2 Guzzle http log
[![Test & Lint](https://github.com/wearesho-team/yii2-guzzle/actions/workflows/php.yml/badge.svg?branch=master)](https://github.com/wearesho-team/yii2-guzzle/actions/workflows/php.yml)
[![Latest Stable Version](https://poser.pugx.org/wearesho-team/yii2-guzzle/v/stable.png)](https://packagist.org/packages/wearesho-team/yii2-guzzle)
[![Total Downloads](https://poser.pugx.org/wearesho-team/yii2-guzzle/downloads.png)](https://packagist.org/packages/wearesho-team/yii2-guzzle)
[![codecov](https://codecov.io/gh/wearesho-team/yii2-guzzle/branch/master/graph/badge.svg)](https://codecov.io/gh/wearesho-team/yii2-guzzle)

Library for storing http queries into database

Compatibility: tested on PHP 8.4, PHP 8.5

## Installation
```bash
composer require wearesho-team/yii2-guzzle:^2.1
```

## Usage
1. Append [Bootstrap](./src/Bootstrap.php) to your application
```php
<?php

use Wearesho\Yii\Guzzle;
use Psr\Http\Message\RequestInterface;

return [
    'bootstrap' => [
        'http-log' => [
            'class' => Guzzle\Bootstrap::class,
            // Logs exclude rules
            'exclude' => [
                // url regular expression
                '/^.*(google).*$/iu',
                // or closure (return true if you don't need to log request)
                fn(RequestInterface $request): bool => $request->getUri()->getHost() === 'zsu.gov.ua'
            ],
            // Guzzle client configuration settings
            'config' => [
                'timeout' => 10,
            ],
        ],
    ],
];
```
2. Use `\Yii::$container` to instantiate [GuzzleHttp\Client](http://docs.guzzlephp.org) and send requests to log them
3. Use [Guzzle\Log\Request](./src/Log/Request.php), [Guzzle\Log\Response](./src/Log/Response.php), [Guzzle\Log\Exception](./src/Log/Exception.php) to find logs

Note: for not UTF-8 request or response body (for example, files)
`(invalid UTF-8 bytes)` will be saved.

### Mask fields in HTTP logs

Configure common masks with `maskFields` in the same bootstrap configuration
that registers the logging middleware.

```php
use Wearesho\Yii\Guzzle\Bootstrap;

return [
    'bootstrap' => [
        'http-log' => [
            'class' => Bootstrap::class,
            'maskFields' => [
                'request' => ['headers' => ['X-Example-Reader'], 'query' => ['invite']],
                'response' => ['headers' => ['Set-Cookie']],
            ],
        ],
    ],
];
```

Add rules for one operation using `LogOptions::MASK_FIELDS`. To supply shared
defaults to an SDK that accepts a preconfigured Guzzle client, pass the same
`maskFields` array to `Log\Middleware` on that client's handler stack.

```php
use GuzzleHttp\RequestOptions;
use Wearesho\Yii\Guzzle\LogOptions;

$client->request('POST', 'https://example.org/books', [
    RequestOptions::JSON => [
        'bookId' => 42,
        'reviewer' => ['email' => 'reader@example.org'],
    ],
    LogOptions::MASK_FIELDS => [
        'request' => ['json' => ['/reviewer/email']],
        'response' => ['json' => ['/notes/*/privateText']],
    ],
]);
```

Both configurations accept the [`MaskFields` array shape](./src/LogOptions.php).
The `request` and `response` sections are optional. Both support `headers`,
`json`, and `form` for URL-encoded bodies. Requests also support `query`.
Each field takes a list of strings. An empty list adds no rules. Unknown keys,
invalid lists, and malformed JSON paths raise an `InvalidArgumentException`
before transport.

- Header names are case-insensitive. Query and form names are case-sensitive
  and matched after URL decoding. Use the full decoded name, such as
  `reviewers[]`. Every occurrence of a matched name is masked.
- JSON paths start with `/` and use slash-separated key names or zero-based
  array indexes. A `*` segment matches each element of an array. Escape
  literal `~`, `/`, and `*` as `~0`, `~1`, and `~2` respectively.
  For example, `/settings/a~1b` addresses the key `a/b` in `settings`.
- If a message has both `json` and `form` rules, its media type selects the
  parser. Use `application/json` or a `+json` type for JSON, or
  `application/x-www-form-urlencoded` for form data.
- Either section can supply a `callback` for custom body formats or dynamic
  names. It receives the body string and the lowercase media type without
  parameters, or an empty string when `Content-Type` is absent, and returns
  the string to log. Default callbacks run before request-option callbacks.
  Built-in body rules then run on the result.

The middleware writes `[masked]` for selected values before handing copies
to the repository. Synchronous and queue repositories use the same copies.
If a body cannot be read safely or parsed by the selected format or callback,
the entire logged body is replaced with `[masked]`. A masked exchange uses
this fallback for non-seekable streams to avoid consuming them. The server
and caller receive the original messages. The repository receives the original
exception on failure. The built-in repositories store only its type and
selected trace fields. Custom repositories can use the masked request and
response arguments for message data, since an exception may contain original
messages or other raw details.

### Log using Queue
Sometimes it is not possible to use synchronous saving of query logs
when the query was executed during an initiated database transaction. 
In this case it is possible that the transaction will not be saved
and the logs will be lost.

The recommended solution is to use [QueueRepository](./src/Log/QueueRepository.php)
to save the logs. To do this, configure Bootstrap this way:

```php
<?php

use Wearesho\Yii\Guzzle;
use Psr\Http\Message\RequestInterface;

return [
    'bootstrap' => [
        'http-log' => [
            'class' => Guzzle\Bootstrap::class,
            // Here you configure repository
            'repository' => [
                'class' => Guzzle\Log\QueueRepository::class,
            ],
            // Logs exclude rules
            'exclude' => [
                // your rules
            ],
            // Guzzle client configuration settings
            'config' => [
                'timeout' => 10,
            ],
        ],
    ],
];
```

Also, you have the option to implement your own
[RepositoryInterface](./src/Log/RepositoryInterface.php) and use it.

## TODO
- Tests for [Job](./src/Log/Job.php)

## Contributors
- [Alexander <horat1us> Letnikow](mailto:reclamme@gmail.com)
- [Roman <KartaviK> Varkuta](mailto:roman.varkuta@gmail.com)

## License
[MIT](./LICENSE)
