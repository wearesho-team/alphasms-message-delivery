<?php

declare(strict_types=1);

namespace Wearesho\Delivery\AlphaSms;

use Wearesho\Delivery as D;

final readonly class WebhookParser implements D\WebhookParserInterface
{
    private D\Scope $scope;

    public function __construct(string $account, #[\SensitiveParameter] private string $apiKey)
    {
        if (trim($apiKey) === '') {
            throw new \InvalidArgumentException('Missing API key');
        }
        $this->scope = new D\Scope(Service::NAME, $account);
    }

    public function scope(): D\Scope
    {
        return $this->scope;
    }

    public function parse(string $body, array $headers): array
    {
        $signature = Wire::header($headers, 'X-Signature');
        if (!hash_equals(hash('sha256', $body . $this->apiKey), $signature)) {
            throw new D\AuthenticationException('Invalid signature');
        }
        return [Report::parse($this->scope, Wire::decode($body))];
    }
}
