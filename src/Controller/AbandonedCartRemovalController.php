<?php

declare(strict_types=1);

namespace MailCampaigns\AbandonedCart\Controller;

use MailCampaigns\AbandonedCart\Core\Checkout\AbandonedCart\AbandonedCartRemovalFeed;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

final class AbandonedCartRemovalController
{
    public function __construct(private readonly AbandonedCartRemovalFeed $feed)
    {
    }

    public function read(Request $request): JsonResponse
    {
        $parameters = $request->query->all();
        $salesChannelId = $parameters['salesChannelId'] ?? null;
        $cursor = $parameters['cursor'] ?? AbandonedCartRemovalFeed::INITIAL_CURSOR;
        if (!is_string($salesChannelId) || !preg_match('/\A[0-9a-f]{32}\z/', $salesChannelId)
            || !is_string($cursor) || !preg_match(AbandonedCartRemovalFeed::CURSOR_PATTERN, $cursor)
        ) {
            return new JsonResponse(['error' => 'Invalid sales channel or removal cursor.'], 400);
        }

        return new JsonResponse($this->feed->read($salesChannelId, $cursor));
    }
}
