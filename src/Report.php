<?php

declare(strict_types=1);

namespace Wearesho\Delivery\AlphaSms;

use Wearesho\Delivery as D;

/** @internal Shared by status queries and authenticated JSON callbacks. */
final class Report
{
    public static function parse(D\Scope $scope, array $data, ?D\Reference $query = null): D\DeliveryReceipt
    {
        $client = Wire::id($data['id'] ?? null);
        $gateway = Wire::id($data['msg_id'] ?? null);
        $channel = $data['type'] ?? null;
        $status = $data['status'] ?? null;
        if (
            !is_string($status) || trim($status) === '' || ($client === null && $gateway === null)
            || (isset($data['id']) && ($client === null || !preg_match('/^[1-9]\d*$/D', $client)))
            || (isset($data['msg_id']) && $gateway === null)
            || ($channel === null && ($status !== 'REJECTED' || $client === null || $gateway !== null))
            || ($channel !== null && !in_array($channel, ['sms', 'viber'], true))
            || ($query !== null && $query->clientId !== $client)
            || ($query?->gatewayId !== null && $gateway !== null && $query->gatewayId !== $gateway)
        ) {
            throw new D\Exception('Invalid AlphaSMS report');
        }
        $time = $data['updated'] ?? null;
        $at = null;
        if ($time !== null) {
            if (is_string($time) && str_ends_with($time, 'Z')) {
                $time = substr($time, 0, -1) . '+00:00';
            }
            $at = is_string($time) && !str_contains($time, "\0")
                ? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $time) : false;
            if (!$at || $at->format('Y-m-d\TH:i:sP') !== $time) {
                throw new D\Exception('Expected provider time with offset');
            }
        }
        $state = match ($status) {
            'QUEUED' => D\DeliveryStatus::Queued,
            'ACCEPTED', 'ROUTING' => D\DeliveryStatus::Accepted,
            'DELIVERED', 'REPLIED' => D\DeliveryStatus::Delivered,
            'PARTIALLY DELIVERED' => D\DeliveryStatus::Partial,
            'READ' => D\DeliveryStatus::Read,
            'EXPIRED' => D\DeliveryStatus::Expired,
            'DELETED' => D\DeliveryStatus::Cancelled,
            'NO ROUTE', 'SIM FULL', 'UNDELIVERABLE' => D\DeliveryStatus::Undelivered,
            'REJECTED', 'FILTERED', 'INVALID DESTINATION ADDRESS',
            'INVALID SOURCE ADDRESS' => D\DeliveryStatus::Rejected,
            default => D\DeliveryStatus::Unknown,
        };
        $reason = $data['status_detail'] ?? null;
        if (!is_string($reason) || !preg_match('/^[a-z0-9._-]{1,100}$/iD', $reason)) {
            $reason = null;
        }
        $facts = [$client, $gateway, $status, $channel, $at?->getTimestamp(), $reason];
        return new D\DeliveryReceipt(
            new D\Reference($scope, $gateway, $client),
            ($query ? 'poll:' : 'hook:') . hash('sha256', json_encode($facts, JSON_THROW_ON_ERROR)),
            $state,
            $status,
            $at,
            $channel,
            $reason,
        );
    }
}
