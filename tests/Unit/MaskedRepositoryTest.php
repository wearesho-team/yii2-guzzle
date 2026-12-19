<?php

declare(strict_types=1);

namespace Wearesho\Yii\Guzzle\Tests\Unit;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Wearesho\Yii\Guzzle\Bootstrap;
use Wearesho\Yii\Guzzle\Log;
use Wearesho\Yii\Guzzle\LogOptions;
use Wearesho\Yii\Guzzle\Tests\TestCase;
use yii\queue\Queue;

class MaskedRepositoryTest extends TestCase
{
    public function testBootstrapDefaultsApplyBeforeBothRepositoryTypesStoreExchange(): void
    {
        $request = new Request(
            'POST',
            'https://example.org/books?invite=one&bookId=42',
            ['X-Request-Id' => 'book-42'],
            '{"email":"reader@example.org","bookId":42}',
        );
        $response = new Response(
            422,
            ['Set-Cookie' => 'cookie'],
            '{"message":"Review is required","privateText":"note"}',
        );
        $exception = new RequestException('Review is required', $request, $response);
        $queue = $this->createMock(Queue::class);
        $queue->expects($this->once())->method('push')->willReturnCallback(
            function (Log\Job $job) use ($queue): void {
                $payload = serialize($job);
                self::assertStringNotContainsString('reader@example.org', $payload);
                self::assertStringNotContainsString('privateText":"note', $payload);
                self::assertStringNotContainsString('invite=one', $payload);
                self::assertStringContainsString('book-42', $payload);
                self::assertStringContainsString('Review is required', $payload);
                unserialize($payload, ['allowed_classes' => [Log\Job::class]])->execute($queue);
            },
        );

        $repositories = [
            ['class' => Log\SyncRepository::class],
            ['class' => Log\QueueRepository::class, 'queue' => $queue],
        ];
        foreach ($repositories as $repository) {
            (new Bootstrap([
                'repository' => $repository,
                'maskFields' => [
                    'request' => ['query' => ['invite'], 'json' => ['/email']],
                    'response' => ['headers' => ['set-cookie']],
                ],
            ]))->bootstrap(\Yii::$app);
            \Yii::$container->get(HandlerStack::class)->setHandler(new MockHandler([$exception]));
            $client = \Yii::$container->get(ClientInterface::class);
            try {
                $client->send($request, [
                    LogOptions::MASK_FIELDS => ['response' => ['json' => ['/privateText']]],
                ]);
                self::fail('The request must be rejected.');
            } catch (RequestException $caught) {
                self::assertSame($exception, $caught);
            }
        }

        $requests = Log\Request::find()->all();
        $responses = Log\Response::find()->all();
        $exceptions = Log\Exception::find()->all();
        self::assertCount(2, $requests);
        self::assertCount(2, $responses);
        self::assertCount(2, $exceptions);
        foreach ($requests as $record) {
            self::assertSame('https://example.org/books?invite=%5Bmasked%5D&bookId=42', $record->uri);
            self::assertSame('{"email":"[masked]","bookId":42}', $record->body);
            self::assertSame(['book-42'], $record->headers['X-Request-Id']);
        }
        foreach ($responses as $record) {
            self::assertSame('{"message":"Review is required","privateText":"[masked]"}', $record->body);
            self::assertSame(['[masked]'], $record->headers['Set-Cookie']);
            self::assertEquals(422, $record->status);
        }
        foreach ($exceptions as $record) {
            self::assertSame(RequestException::class, $record->type);
            self::assertNotEmpty($record->trace);
        }
    }
}
