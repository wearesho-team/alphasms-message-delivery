<?php

declare(strict_types=1);

namespace Wearesho\Delivery\AlphaSms;

use Wearesho\Delivery as D;
use Psr\Http\Message\ResponseInterface;
use GuzzleHttp;

class Service implements D\RequestPlannerInterface, D\StatusProviderInterface
{
    public const NAME = 'alphasms';

    public const CHANNEL_SMS = 'sms';
    public const CHANNEL_VIBER = 'viber';

    protected const BASE_URI = 'https://api.alphasms.ua/api/json.php';

    public function __construct(
        private readonly ConfigInterface $config,
        private readonly GuzzleHttp\ClientInterface $client,
        string $account,
        private readonly ?\Closure $nextClientId = null,
        private readonly int $maxBatch = 100,
    ) {
        if ($maxBatch < 1) {
            throw new \InvalidArgumentException('Invalid batch limit');
        }
        $this->scope = new D\Scope(self::NAME, $account);
    }

    private readonly D\Scope $scope;

    public function scope(): D\Scope
    {
        return $this->scope;
    }

    public function balance(): D\BalanceInterface
    {
        $response = $this->sendRequest([
            ['type' => 'balance',],
        ]);
        $balanceResponse = reset($response);
        if (!array_key_exists('success', $balanceResponse)) {
            throw new D\Exception(
                "Invalid Balance Response body: missing success key",
                4001,
            );
        }
        if (!array_key_exists('data', $balanceResponse) || !is_array($balanceResponse['data'])) {
            throw new D\Exception(
                "Invalid Balance Response body: missing success key",
                4002,
            );
        }
        $balance = $balanceResponse['data'];
        if (!array_key_exists('amount', $balance)) {
            throw new D\Exception(
                "Invalid Balance Response data: missing amount key",
                4011
            );
        }
        if (!array_key_exists('currency', $balance)) {
            throw new D\Exception(
                "Invalid Balance Response data: missing currency key",
                4012
            );
        }
        return new D\Balance(
            (float)$balance['amount'],
            $balance['currency'],
        );
    }

    /**
     * @throws D\Exception
     */
    public function voiceOtp(VoiceOtp\Request $request): VoiceOtp\Response
    {
        $response = $this->sendRequest([
            $request,
        ]);
        return VoiceOtp\Response::parse(reset($response)['data']);
    }

    /**
     * @throws D\Exception
     */
    public function telegramOtp(TelegramOtp\Request $request): TelegramOtp\Response
    {
        $requestBody = $request->jsonSerialize();
        $webhookUrl = $this->config->getWebhookUrl();
        if (!array_key_exists('hook', $requestBody) && !is_null($webhookUrl)) {
            $requestBody['hook'] = $webhookUrl;
        }

        $response = $this->sendRequest([
            $requestBody,
        ]);
        $responseItem = reset($response);
        if (!is_array($responseItem) || !array_key_exists('success', $responseItem)) {
            throw new D\Exception(
                "Missing success key in responseItem",
                8001
            );
        }
        if ($responseItem['success'] !== true) {
            throw new D\Exception(
                $responseItem['error'] ?? "Unknown error, missing error key in responseItem.",
                2002
            );
        }
        if (!array_key_exists('data', $responseItem) || !is_array($responseItem['data'])) {
            throw new D\Exception(
                "Missing data key in responseItem",
                8002
            );
        }
        return TelegramOtp\Response::parse($responseItem['data']);
    }

    /** @param list<D\Attempt> $attempts */
    public function planRequests(array $attempts): array
    {
        $allocate = $this->nextClientId ?? throw new \LogicException('Configure an account-wide ID allocator');
        foreach ($attempts as $attempt) {
            // Validate every message before consuming any sequence values.
            $this->getRequestBody(1, $attempt->message);
        }
        $requests = [];
        foreach (array_chunk($attempts, $this->maxBatch) as $chunk) {
            $prepared = [];
            foreach ($chunk as $attempt) {
                $id = $allocate($this->scope);
                if (!is_string($id)) {
                    throw new \InvalidArgumentException('The allocator must return a decimal string');
                }
                self::clientNumber($id);
                $prepared[] = new D\Attempt($attempt->id, $attempt->message, clientId: $id);
            }
            $requests[] = new D\Request($this->scope, D\Plan::id(), ...$prepared);
        }
        return $requests;
    }

    public function validate(D\Request $request): void
    {
        $this->payload($request);
    }

    private function payload(D\Request $request): array
    {
        $this->scope->assertMatches($request->scope);
        if (count($request->attempts) > $this->maxBatch) {
            throw new \InvalidArgumentException('Request exceeds configured batch limit');
        }
        $data = [];
        foreach ($request->attempts as $attempt) {
            if ($attempt->recipientKey !== null) {
                throw new \InvalidArgumentException('AlphaSMS uses a client ID instead of a receiver key');
            }
            $data[] = $this->getRequestBody(self::clientNumber($attempt->clientId), $attempt->message);
        }
        return $data;
    }

    private static function clientNumber(?string $id): int
    {
        if ($id === null || (int)$id < 1 || (string)(int)$id !== $id) {
            throw new \InvalidArgumentException('Expected a positive canonical numeric client ID');
        }
        return (int)$id;
    }

    /** Duplicate responses for an ID are equally unsafe as a missing response. */
    private static function index(array $items): array
    {
        $index = [];
        foreach ($items as $item) {
            if (!is_array($item) || !is_array($item['data'] ?? null)) {
                continue;
            }
            $id = Wire::id($item['data']['id'] ?? null);
            if ($id !== null) {
                $index[$id] = array_key_exists($id, $index) ? null : $item;
            }
        }
        return $index;
    }

    public function submit(D\Request $request): array
    {
        $items = self::index($this->sendRequest($this->payload($request)));
        $results = [];
        foreach ($request->attempts as $attempt) {
            $item = $items[$attempt->clientId] ?? [];
            $id = Wire::id($item['data']['msg_id'] ?? null);
            $success = $item['success'] ?? null;
            $channel = D\Options::get($attempt->message, D\Options::CHANNEL) ?? self::CHANNEL_SMS;
            $status = match (true) {
                ($item['data']['type'] ?? $channel) !== $channel => D\SubmissionStatus::Unknown,
                $success === true && $id !== null => D\SubmissionStatus::Accepted,
                $success === false && !isset($item['data']['msg_id']) && is_string($item['error'] ?? null)
                    => D\SubmissionStatus::Rejected,
                default => D\SubmissionStatus::Unknown,
            };
            $results[] = new D\SubmissionResult(
                $attempt->id,
                $status,
                $status === D\SubmissionStatus::Accepted ? $id : null,
                $status === D\SubmissionStatus::Rejected ? 'REJECTED' : null,
            );
        }
        return $results;
    }

    public function lookup(D\Reference ...$references): iterable
    {
        $queries = [];
        foreach ($references as $ref) {
            $this->scope->assertMatches($ref->scope);
            $id = self::clientNumber($ref->clientId);
            if (isset($queries[$id]) || $ref->recipientKey !== null) {
                throw new \InvalidArgumentException('Duplicate client ID or unexpected receiver key');
            }
            $queries[$id] = ['type' => 'status', 'id' => $id];
        }
        return $queries ? $this->reports($references, array_values($queries)) : [];
    }

    private function reports(array $references, array $queries): iterable
    {
        try {
            $items = self::index($this->sendRequest($queries));
        } catch (D\Exception $error) {
            throw new D\LookupException(array_values($references), previous: $error);
        }
        $failed = [];
        foreach ($references as $ref) {
            $item = $items[$ref->clientId] ?? [];
            if (($item['success'] ?? null) === true) {
                try {
                    $receipt = Report::parse($this->scope, $item['data'], $ref);
                } catch (D\Exception) {
                    $failed[] = $ref;
                    continue;
                }
                yield $receipt;
            } else {
                $failed[] = $ref;
            }
        }
        if ($failed) {
            throw new D\LookupException($failed);
        }
    }

    protected function getRequestBody(int $id, D\MessageInterface $message): array
    {
        $senderName = D\Options::get($message, D\Options::SENDER_NAME)
            ?? $this->config->getSenderName();
        $messageChannel = D\Options::get($message, D\Options::CHANNEL)
            ?? self::CHANNEL_SMS;
        if (
            !in_array($messageChannel, [self::CHANNEL_SMS, self::CHANNEL_VIBER], true)
            || !is_string($senderName) || trim($senderName) === '' || trim($message->getText()) === ''
            || !preg_match('/^\+?[1-9]\d{6,14}$/D', $message->getRecipient())
        ) {
            throw new \InvalidArgumentException('Invalid channel, recipient, sender or message');
        }

        $request = [
            'id' => $id,
            'type' => $messageChannel,
            'phone' => $message->getRecipient(),
        ];
        $webhookUrl = D\Options::get($message, Options::WEBHOOK_URL)
            ?? $this->config->getWebhookUrl();
        if (!is_null($webhookUrl)) {
            if (
                !is_string($webhookUrl) || !filter_var($webhookUrl, FILTER_VALIDATE_URL)
                || parse_url($webhookUrl, PHP_URL_SCHEME) !== 'https'
            ) {
                throw new \InvalidArgumentException('Expected an HTTPS callback URL');
            }
            $request['hook'] = $webhookUrl;
        }

        $channelDependentOptions = [
            'signature' => $senderName,
            'message' => $message->getText(),
        ];
        if (!is_null($ttl = D\Options::get($message, D\Options::TTL))) {
            $sms = $messageChannel === self::CHANNEL_SMS;
            if (!is_int($ttl) || $ttl < ($sms ? 3600 : 60) || ($sms && $ttl > 259200)) {
                throw new \InvalidArgumentException('Invalid message lifetime');
            }
            $channelDependentOptions['lifetime'] = $ttl;
        }

        foreach ($channelDependentOptions as $option => $value) {
            $request[$messageChannel . '_' . $option] = $value;
        }
        if ($messageChannel === self::CHANNEL_VIBER) {
            $request['viber_type'] = 'text';
        }
        return $request;
    }

    private function sendRequest(array $data): array
    {
        $body = [
            'auth' => $this->config->getApiKey(),
            'data' => $data,
        ];
        try {
            $response = $this->parseResponse(
                $this->client->request('POST', static::BASE_URI, [
                    GuzzleHttp\RequestOptions::JSON => $body,
                ])
            );
        } catch (GuzzleHttp\Exception\GuzzleException $e) {
            throw new D\Exception(
                $e->getMessage(),
                $e->getCode(),
                $e
            );
        }

        $this->validateResponse($response);
        return $response['data'];
    }

    private function parseResponse(ResponseInterface $response): array
    {
        try {
            $parsed = json_decode(
                $response->getBody()->__toString(),
                true,
                32,
                JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING
            );
            return is_array($parsed) ? $parsed : throw new D\Exception('Expected an object response');
        } catch (\JsonException $exception) {
            throw new D\Exception(
                "Invalid JSON in response body",
                $exception->getCode(),
                $exception
            );
        }
    }

    private function validateResponse(array &$responseBody): void
    {
        if (!array_key_exists('success', $responseBody)) {
            throw new D\Exception(
                "Invalid body: missing success key",
                1001
            );
        }
        if ($responseBody['success'] !== true) {
            $errorMessage = $responseBody['error'] ?? "Unknown error, missing error key in response.";
            throw new D\Exception(
                $errorMessage,
                2001
            );
        }
        if (!array_key_exists('data', $responseBody)) {
            throw new D\Exception(
                "Invalid body: missing data key",
                1002
            );
        }
        if (!is_array($responseBody['data'])) {
            throw new D\Exception(
                "Invalid body: data is not an array.",
                3001
            );
        }
        if (count($responseBody['data']) < 1) {
            throw new D\Exception(
                "Invalid body: data is empty.",
                3002
            );
        }
    }
    // endregion
}
