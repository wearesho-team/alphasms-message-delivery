# AlphaSMS 4.0 migration

This draft targets [message-delivery 3.0](https://github.com/wearesho-team/message-delivery/pull/15) on PHP 8.4+.
The draft pins the reviewed commit for tests. Replace the pin with `^3.0` and refresh the lock before release.
Upgrade all consumers of the core interfaces together. Keep the previous adapter major for core 2.x.

## Ordinary SMS

Configure the provider and durable repository in the application container.
Bind `D\SenderInterface` to `$sender`. The caller needs only messages.

```php
use Wearesho\Delivery as D;

$next = static fn(D\Scope $scope): string =>
    (string)$pdo->query("SELECT nextval('example_sms_client_id')")->fetchColumn();
$adapter = new D\AlphaSms\Service($config, $client, 'example', nextClientId: $next);
$sender = new D\Sender($adapter, $repository);

$result = $sender->send(new D\Message('Hello', '+12025550101'));
$results = $sender->batch([$message1, $message2]);
$stage = $result->status->stage();
$latest = $repository->get($result->attemptId)?->status();
```

Create the PostgreSQL sequence once. All producers for this account must share
it, starting above previously allocated IDs. Use a non-cycling sequence with
values in the positive PHP integer range. Gaps are safe. The configurable
`maxBatch` defaults to 100. Only manual requests can omit the allocator.

Results follow input order. Admission, submission and delivery are distinct.
Use `$latest?->isDelivered()` to recognize Delivered or Read. Verify scope and
access before exposing history. On `D\SubmissionInterrupted`, inspect recorded
attempts by ID. Never automatically repeat a send or batch.

## Low-level transport

Use one `submit()` per prepared wire request for caller-owned IDs.
Choose a stable non-secret account alias. Allocate unique attempt IDs before claim.
Use the history decorator with a durable repository. Direct submissions bypass history.
Only `isAccepted()` confirms intake. Check `$repository->get($id)->status()->isDelivered()` for delivery.
Never retry a timeout or unknown outcome automatically.

## Submission and recovery

```php
use Wearesho\Delivery as D;
use Wearesho\Delivery\AlphaSms;

$adapter = new AlphaSms\Service($config, $client, 'example');
$request = new D\Request(
    $adapter->scope(),
    'request-1',
    new D\Attempt('a', new D\Message('Hi', '+12025550101'), clientId: '12345'),
);
[$result] = (new D\History\Service($adapter, $repository))->submit($request);
$ref = new D\Reference($adapter->scope(), $result->gatewayId, '12345');
try {
    foreach ($adapter->lookup($ref) as $receipt) {
        $repository->apply($receipt);
    }
} catch (D\LookupException $error) {
    $inaccessible = $error->failed;
}
```

Allocate unique positive decimal client IDs across all producers on the same account.
They must round-trip through a PHP integer. [Query by client ID](https://docs.alphasms.ua/api/json/message_status/).
Keep gateway IDs as strings. A refused attempt can lack a gateway ID.
The CLI now asks for an allocated client ID. Balance, voice and Telegram OTP methods
remain separate. All operations use the current synchronous JSON endpoint.

Use international digits with an optional leading plus, SMS or Viber text, and a
trusted HTTPS webhook URL. [SMS lifetime](https://docs.alphasms.ua/api/json/send_sms/)
is 3600–259200 seconds. [Viber lifetime](https://docs.alphasms.ua/api/json/viber/text/)
starts at 60 seconds. Keep callback options under application control.

## Callbacks

```php
$parser = new AlphaSms\WebhookParser('example', $config->getApiKey());
foreach ($parser->parse($rawBytes, $headers) as $report) {
    $outcome = $repository->apply($report);
}
```

Use the original body and header lists such as those from PSR-7. Select credentials
from the trusted route. Reject authentication failures. Acknowledge only after
durable capture and retain unmatched reports for replay. The
[callback](https://docs.alphasms.ua/api/json/webhook/) can indicate partial
delivery with a true success flag. The status field determines the outcome.
Unsupported channels or invalid times raise a delivery exception.
