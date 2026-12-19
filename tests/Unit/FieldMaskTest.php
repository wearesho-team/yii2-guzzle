<?php

declare(strict_types=1);

namespace Wearesho\Yii\Guzzle\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\Utils;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wearesho\Yii\Guzzle\Log\Middleware;
use Wearesho\Yii\Guzzle\Log\RepositoryInterface;
use Wearesho\Yii\Guzzle\LogOptions;

class FieldMaskTest extends TestCase
{
    public function testDefaultsAndPerRequestRulesMaskOnlyRepositoryCopies(): void
    {
        $request = new Request(
            'POST',
            'https://example.org/books?invite=one&book=42&%69nvite=two&book=43',
            ['X-Reader' => ['one', 'two'], 'X-Request-Id' => 'book-42'],
            'email=one&book=42&%65mail=two&items%5B%5D=2&items%5B%5D=3',
        );
        $response = new Response(
            422,
            ['Set-Cookie' => ['one', 'two'], 'X-Request-Id' => 'book-42'],
            '{"notes":[{"privateText":"one","valid":false}],
            "object":{"0":"zero","*":"star","~key/":"note"},"empty":{},"list":[],"large":123456789012345678901}',
        );
        $request->getBody()->seek(2);
        $response->getBody()->seek(3);
        $repository = $this->createMock(RepositoryInterface::class);
        $repository->expects($this->once())->method('save')->willReturnCallback(
            function (Request $loggedRequest, Response $loggedResponse) use ($request, $response): void {
                self::assertNotSame($request, $loggedRequest);
                self::assertNotSame($response, $loggedResponse);
                self::assertSame(['[masked]', '[masked]'], $loggedRequest->getHeader('X-Reader'));
                self::assertSame('book-42', $loggedRequest->getHeaderLine('X-Request-Id'));
                self::assertSame(
                    'https://example.org/books?invite=%5Bmasked%5D&book=42&%69nvite=%5Bmasked%5D&book=43',
                    (string)$loggedRequest->getUri(),
                );
                self::assertSame(
                    'email=%5Bmasked%5D&book=42&%65mail=%5Bmasked%5D&items%5B%5D=2&items%5B%5D=3',
                    (string)$loggedRequest->getBody(),
                );
                self::assertSame(422, $loggedResponse->getStatusCode());
                self::assertSame(['[masked]', '[masked]'], $loggedResponse->getHeader('Set-Cookie'));
                self::assertSame('book-42', $loggedResponse->getHeaderLine('X-Request-Id'));
                self::assertSame(
                    '{"notes":[{"privateText":"[masked]","valid":false}],' . "\n            "
                    . '"object":{"0":"zero","*":"[masked]","~key/":"[masked]"},'
                    . '"empty":{},"list":[],"large":123456789012345678901}',
                    (string)$loggedResponse->getBody(),
                );
            },
        );
        $middleware = new Middleware($repository, maskFields: [
            'request' => ['headers' => ['x-rEADER'], 'query' => ['invite']],
            'response' => ['json' => ['/notes/*/privateText', '/object/*'], 'headers' => ['set-cookie']],
        ]);
        $pending = new Promise();
        $handler = $middleware(function (Request $original, array $options) use ($request, $pending): Promise {
            self::assertSame($request, $original);
            self::assertSame(['one', 'two'], $original->getHeader('X-Reader'));
            self::assertSame(['verify' => true], $options);
            return $pending;
        });
        $result = $handler($request, [
            'verify' => true,
            LogOptions::MASK_FIELDS => [
                'request' => ['form' => ['email']],
                'response' => ['json' => ['/object/~2', '/object/~0key~1']],
            ],
        ]);
        $pending->resolve($response);

        self::assertSame($response, $result->wait());
        self::assertSame(['one', 'two'], $response->getHeader('Set-Cookie'));
        self::assertSame(2, $request->getBody()->tell());
        self::assertSame(3, $response->getBody()->tell());
    }

    #[DataProvider('invalidOptions')]
    public function testInvalidRulesFailBeforeTransport(mixed $value): void
    {
        $repository = $this->createMock(RepositoryInterface::class);
        $repository->expects($this->never())->method('save');
        $handler = (new Middleware($repository))(static function (): never {
            self::fail('Transport was called.');
        });

        $this->expectException(\InvalidArgumentException::class);
        $handler(new Request('GET', 'https://example.org/books'), [LogOptions::MASK_FIELDS => $value]);
    }

    public static function invalidOptions(): iterable
    {
        yield 'null option' => [null];
        yield 'null section' => [['request' => null]];
        yield 'unknown section' => [['reponse' => []]];
        yield 'unknown field' => [['request' => ['header' => []]]];
        yield 'wrong side' => [['response' => ['query' => []]]];
        yield 'associative list' => [['request' => ['json' => ['path' => '/reviewer']]]];
        yield 'invalid header' => [['request' => ['headers' => ['bad header']]]];
        yield 'non-string value' => [['request' => ['query' => [42]]]];
        yield 'missing slash' => [['request' => ['json' => ['reviewer']]]];
        yield 'invalid escape' => [['response' => ['json' => ['/notes/~3']]]];
        yield 'empty path' => [['response' => ['json' => ['']]]];
        yield 'invalid callback' => [['response' => ['callback' => false]]];
    }

    public function testEmptyRulesPassOriginalMessagesToCustomRepository(): void
    {
        $request = new Request('GET', 'https://example.org/books');
        $response = new Response();
        $repository = $this->createMock(RepositoryInterface::class);
        $repository->expects($this->once())->method('save')->with(
            self::identicalTo($request),
            self::identicalTo($response),
        );
        $handler = (new Middleware($repository, maskFields: ['response' => ['json' => []]]))(
            static fn() => new \GuzzleHttp\Promise\FulfilledPromise($response),
        );

        self::assertSame($response, $handler($request, [LogOptions::MASK_FIELDS => []])->wait());
    }

    public function testFallbacksAndRejectedExchangesPreserveOriginalException(): void
    {
        $request = new Request('POST', 'https://example.org/books', [], '{"email":');
        $body = new NoSeekStream(\GuzzleHttp\Psr7\Utils::streamFor('{"privateText":"note"}'));
        $response = new Response(422, ['X-Request-Id' => 'book-42'], $body);
        $withResponse = new RequestException('Validation failed.', $request, $response);
        $withoutResponse = new RequestException('Connection failed.', $request);
        $seen = [];
        $repository = $this->createMock(RepositoryInterface::class);
        $repository->expects($this->exactly(2))->method('save')->willReturnCallback(
            function (Request $loggedRequest, ?Response $loggedResponse, \Throwable $exception) use (&$seen): void {
                self::assertSame('[masked]', (string)$loggedRequest->getBody());
                if ($loggedResponse !== null) {
                    self::assertSame('[masked]', (string)$loggedResponse->getBody());
                    self::assertSame('book-42', $loggedResponse->getHeaderLine('X-Request-Id'));
                }
                $seen[] = [$exception, $loggedResponse?->getStatusCode()];
            },
        );
        $stack = HandlerStack::create(new MockHandler([$withResponse, $withoutResponse]));
        $stack->push(new Middleware($repository, maskFields: [
            'request' => ['json' => ['/email']],
            'response' => ['json' => ['/privateText']],
        ]));
        $client = new Client(['handler' => $stack]);

        foreach ([$withResponse, $withoutResponse] as $expected) {
            try {
                $client->send($request);
                self::fail('The request must be rejected.');
            } catch (RequestException $exception) {
                self::assertSame($expected, $exception);
            }
        }

        self::assertSame([[$withResponse, 422], [$withoutResponse, null]], $seen);
        self::assertSame(0, $body->tell());
        self::assertSame('{"privateText":"note"}', $body->getContents());
    }

    public function testCallbacksComposeBeforeJsonMasksAndFailuresUsePlaceholder(): void
    {
        $repository = $this->createMock(RepositoryInterface::class);
        $storedBodies = [];
        $repository->expects($this->exactly(2))->method('save')->willReturnCallback(
            function (Request $request) use (&$storedBodies): void {
                $storedBodies[] = (string)$request->getBody();
            },
        );
        $middleware = new Middleware($repository, maskFields: [
            'request' => [
                'callback' => static fn(string $body): string => str_replace('text:', '', $body),
                'json' => ['/privateText'],
            ],
        ]);
        $stack = HandlerStack::create(new MockHandler([new Response(), new Response()]));
        $stack->push($middleware);
        $client = new Client(['handler' => $stack]);
        $request = new Request(
            'POST',
            'https://example.org/books',
            ['Content-Type' => 'application/example; charset=utf-8'],
            'text:{"privateText":"note","bookId":41}',
        );
        $client->send($request, [LogOptions::MASK_FIELDS => [
            'request' => ['callback' => static function (string $body, string $mediaType): string {
                self::assertSame('application/example', $mediaType);
                self::assertStringStartsWith('{', $body);
                return str_replace('41', '42', $body);
            }],
        ]]);
        $client->send($request, [LogOptions::MASK_FIELDS => [
            'request' => ['callback' => static fn() => throw new \RuntimeException('Parser failed.')],
        ]]);

        self::assertSame(['{"privateText":"[masked]","bookId":42}', '[masked]'], $storedBodies);
    }

    public function testResponseFormMasksPreserveRepeatedValuesAndDetectMalformedInput(): void
    {
        $responses = [
            new Response(
                200,
                ['Content-Type' => 'application/x-www-form-urlencoded'],
                'note=a&book=42&n%6Fte=b&book=43',
            ),
            new Response(200, ['Content-Type' => 'application/x-www-form-urlencoded'], 'note=a%2'),
        ];
        $stack = HandlerStack::create(new MockHandler($responses));
        $bodies = [];
        $repository = $this->createMock(RepositoryInterface::class);
        $repository->expects($this->exactly(2))->method('save')->willReturnCallback(
            function (Request $request, Response $response) use (&$bodies): void {
                $bodies[] = (string)$response->getBody();
            },
        );
        $stack->push(new Middleware($repository, maskFields: [
            'response' => ['form' => ['note'], 'json' => ['/note']],
        ]));
        $client = new Client(['handler' => $stack]);

        foreach ($responses as $expected) {
            self::assertSame($expected, $client->get('https://example.org/books'));
        }

        self::assertSame(['note=%5Bmasked%5D&book=42&n%6Fte=%5Bmasked%5D&book=43', '[masked]'], $bodies);
    }

    public function testConcurrentRequestsCanCompleteInReverseOrder(): void
    {
        $records = [];
        $repository = $this->createMock(RepositoryInterface::class);
        $repository->expects($this->exactly(2))->method('save')->willReturnCallback(
            function (Request $request, Response $response) use (&$records): void {
                $records[(string)$request->getUri()] = (string)$response->getBody();
            },
        );
        $first = new Promise();
        $second = new Promise();
        $responses = [$first, $second];
        $handler = (new Middleware($repository))(function () use (&$responses): Promise {
            return array_shift($responses);
        });
        $requestA = new Request('GET', 'https://example.org/books/42');
        $requestB = new Request('GET', 'https://example.org/books/43');
        $resultA = $handler($requestA, [LogOptions::MASK_FIELDS => ['response' => ['json' => ['/a']]]]);
        $resultB = $handler($requestB, [LogOptions::MASK_FIELDS => ['response' => ['json' => ['/b']]]]);

        $second->resolve(new Response(200, [], '{"a":"a","b":"b"}'));
        $first->resolve(new Response(200, [], '{"a":"a","b":"b"}'));
        Utils::all([$resultA, $resultB])->wait();

        self::assertSame([
            'https://example.org/books/43' => '{"a":"a","b":"[masked]"}',
            'https://example.org/books/42' => '{"a":"[masked]","b":"b"}',
        ], $records);
    }
}
