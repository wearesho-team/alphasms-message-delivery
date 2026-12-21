<?php

declare(strict_types=1);

namespace Wearesho\Delivery\AlphaSms\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Wearesho\Delivery as D;
use Wearesho\Delivery\AlphaSms as A;

final class SenderTest extends TestCase
{
    private function adapter(MockHandler $http, ?\Closure $allocate, int $limit = 1): A\Service
    {
        $client = new Client(['handler' => $http]);
        return new A\Service(new A\Config('key', 'Example'), $client, 'test', $allocate, $limit);
    }

    private function response(int ...$ids): Response
    {
        $items = array_map(fn($id) => ['success' => true, 'data' => ['id' => $id, 'msg_id' => "g$id"]], $ids);
        return new Response(200, [], json_encode(['success' => true, 'data' => $items], JSON_THROW_ON_ERROR));
    }

    public function testSendAndOrderedChunks(): void
    {
        $i = 0;
        $allocate = function (D\Scope $scope) use (&$i): string {
            self::assertSame('test', $scope->account);
            return (string)++$i;
        };
        $http = new MockHandler([$this->response(1), $this->response(3, 2), $this->response(4)]);
        $history = new D\History\MemoryRepository();
        $sender = new D\Sender($this->adapter($http, $allocate, 2), $history);
        $message = new D\Message('Hello', '+12025550101');
        $results = [$sender->send($message), ...$sender->batch([$message, $message, $message])];
        foreach ($results as $position => $result) {
            $id = (string)($position + 1);
            $attempt = $history->get($result->attemptId)->attempt;
            self::assertSame($id, $attempt->clientId);
            self::assertNull($attempt->recipientKey);
            self::assertSame($result->attemptId, $result->submission->attemptId);
            self::assertSame('g' . $id, $result->submission->gatewayId);
            self::assertSame(D\Status::Accepted, $result->status);
        }
        self::assertCount(0, $http);
    }

    public function testAllocationAndLateValidationBeforeTransport(): void
    {
        $http = new MockHandler([$this->response(1)]);
        $message = new D\Message('Hello', '+12025550101');
        foreach ([null, fn() => null, fn() => '01', fn() => '0', fn() => PHP_INT_MAX . '0', fn() => '1'] as $allocate) {
            try {
                $sender = new D\Sender($this->adapter($http, $allocate), new D\History\MemoryRepository());
                $sender->batch([$message, $message]);
                self::fail('Invalid or repeated ID');
            } catch (\LogicException) {
                self::assertCount(1, $http);
            }
        }
        $adapter = $this->adapter($http, fn() => self::fail('Sequence consumed before validation'));
        $this->expectException(\InvalidArgumentException::class);
        D\Plan::prepare($adapter, [$message, new D\Message('', 'bad')]);
    }

    public function testInvalidLimit(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->adapter(new MockHandler(), null, 0);
    }
}
