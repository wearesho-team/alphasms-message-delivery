<?php

declare(strict_types=1);

namespace Wearesho\Delivery\AlphaSms\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Wearesho\Delivery as D;
use Wearesho\Delivery\AlphaSms as A;

final class ReportsTest extends TestCase
{
    private function service(MockHandler $handler): A\Service
    {
        return new A\Service(new A\Config('key', 'Example'), new Client(['handler' => $handler]), 'example');
    }

    private function response(array $items): Response
    {
        return new Response(200, [], json_encode(['success' => true, 'data' => $items], JSON_THROW_ON_ERROR));
    }

    public function testMalformedAndDuplicateSiblingsStayUnknown(): void
    {
        $ok = ['success' => true, 'data' => ['id' => 1, 'msg_id' => '42']];
        $service = $this->service(new MockHandler([$this->response([
            'bad', ['success' => true, 'data' => 'bad'],
            $ok, $ok, ['success' => true, 'data' => ['id' => 2]],
            ['success' => true, 'data' => ['id' => 3, 'msg_id' => '90000000000000000001']],
        ])]));
        $attempts = [];
        foreach (range(1, 4) as $id) {
            $attempts[] = new D\Attempt("a$id", new D\Message('Hi', '+12025550101'), (string)$id);
        }
        $items = $service->submit(new D\Request($service->scope(), 'op', ...$attempts));
        self::assertSame([null, null, '90000000000000000001', null], array_column($items, 'gatewayId'));
        self::assertSame(['Unknown', 'Unknown', 'Accepted', 'Unknown'], array_column(array_column(
            $items,
            'status',
        ), 'value'));
    }

    public function testEagerValidation(): void
    {
        $service = $this->service(new MockHandler());
        $valid = new D\Reference($service->scope(), clientId: '123');
        $message = new D\Message('Hi', '12025550101');
        foreach ([null, '0', '01', '-1', '9999999999999999999999999'] as $id) {
            try {
                $service->submit(new D\Request($service->scope(), 'op', new D\Attempt('a', $message, $id)));
                self::fail('Invalid ID');
            } catch (\InvalidArgumentException $error) {
                self::assertStringContainsString('client ID', $error->getMessage());
            }
        }
        $other = new D\Reference(new D\Scope('alphasms', 'other'), clientId: '3');
        foreach ([$valid, $other, new D\Reference($service->scope(), 'gateway')] as $invalid) {
            try {
                $service->lookup($valid, $invalid);
                self::fail('Validation deferred');
            } catch (\InvalidArgumentException $error) {
                self::assertNotEmpty($error->getMessage());
            }
        }
    }

    public function testCoreRejectsClientIdReuseBeforeDispatch(): void
    {
        $service = $this->service(new MockHandler());
        $message = new D\Message('Hi', '12025550101');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Duplicate clientId');
        $service->submit(new D\Request(
            $service->scope(),
            'op',
            new D\Attempt('a', $message, '42'),
            new D\Attempt('b', $message, '42'),
        ));
    }

    public function testUtcAndInvalidReports(): void
    {
        $data = ['id' => 123, 'type' => 'sms', 'status' => 'DELIVERED', 'status_detail' => 'arbitrary text'];
        $first = $this->parse($data + ['updated' => '2026-01-02T03:04:05Z']);
        $second = $this->parse($data + ['updated' => '2026-01-02T03:04:05+00:00']);
        self::assertTrue($first->equals($second));
        self::assertNull($first->reason);
        $naive = $data + ['updated' => '2026-01-02T03:04:05'];
        foreach ([$naive, ['msg_id' => '1', 'status' => 'REJECTED']] as $invalid) {
            try {
                $this->parse($invalid);
                self::fail('Malformed receipt accepted');
            } catch (D\Exception $error) {
                self::assertNotEmpty($error->getMessage());
            }
        }
    }

    public function testPartialLookup(): void
    {
        $handler = new MockHandler([$this->response([
            'bad', ['success' => true, 'data' => 'bad'],
            ['success' => false, 'data' => ['id' => 2]],
            ['success' => true, 'data' => ['id' => 3, 'msg_id' => 'other', 'type' => 'sms', 'status' => 'DELIVERED']],
            ['success' => true, 'data' => ['id' => 1, 'type' => 'viber', 'status' => 'READ']],
        ])]);
        $service = $this->service($handler);
        $scope = $service->scope();
        $a = new D\Reference($scope, '9', '1');
        $b = new D\Reference($scope, clientId: '2');
        $c = new D\Reference($scope, '8', '3');
        $results = [];
        try {
            foreach ($service->lookup($a, $b, $c) as $report) {
                $results[] = $report;
            }
            self::fail('Expected lookup failure');
        } catch (D\LookupException $error) {
            self::assertSame([$b, $c], $error->failed);
        }
        self::assertCount(1, $results);
        self::assertSame(D\DeliveryStatus::Read, $results[0]->status);
        self::assertNull($results[0]->occurredAt);
        $payload = json_decode((string)$handler->getLastRequest()->getBody(), true);
        self::assertSame(['type' => 'status', 'id' => 1], $payload['data'][0]);
    }

    private function parse(array $data): D\DeliveryReceipt
    {
        $body = json_encode($data, JSON_THROW_ON_ERROR);
        $parser = new A\WebhookParser('example', 'key');
        return $parser->parse($body, ['x-Signature' => [hash('sha256', $body . 'key')]])[0];
    }

    public function testSignedReceipts(): void
    {
        $data = ['id' => '123', 'type' => 'viber', 'msg_id' => '009', 'updated' => '2026-01-02T03:04:05+02:00'];
        $partial = $data + ['status' => 'PARTIALLY DELIVERED', 'success' => true];
        $report = $this->parse($partial);
        self::assertSame('009', $report->reference->gatewayId);
        self::assertSame(D\DeliveryStatus::Partial, $report->status);
        self::assertSame(7200, $report->occurredAt->getOffset());
        self::assertTrue($report->equals($this->parse($partial + ['retry' => 2])));
        self::assertSame(D\DeliveryStatus::Delivered, $this->parse($data + ['status' => 'REPLIED'])->status);
        $refusal = ['id' => 123, 'status' => 'REJECTED'];
        self::assertNull($this->parse($refusal)->reference->gatewayId);
        $this->expectException(D\Exception::class);
        $this->parse($refusal + ['type' => 'telegram']);
    }

    public function testSignatureCoversExactBytesAndRejectsDuplicateHeaders(): void
    {
        $parser = new A\WebhookParser('example', 'key');
        $auth = [hash('sha256', '{}key')];
        $duplicate = ['X-Signature' => $auth, 'x-signature' => $auth];
        foreach ([[], $duplicate, ['X-Signature' => $auth]] as $headers) {
            try {
                $parser->parse('{} ', $headers);
                self::fail('Authentication bypassed');
            } catch (D\AuthenticationException $error) {
                self::assertNotEmpty($error->getMessage());
            }
        }
    }
}
