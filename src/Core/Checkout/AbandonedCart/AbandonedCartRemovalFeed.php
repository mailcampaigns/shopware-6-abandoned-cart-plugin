<?php

declare(strict_types=1);

namespace MailCampaigns\AbandonedCart\Core\Checkout\AbandonedCart;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\ParameterType;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final class AbandonedCartRemovalFeed implements EventSubscriberInterface
{
    public const INITIAL_CURSOR = '0:00000000000000000000000000000000';
    public const CURSOR_PATTERN = '/\A(?:0|[1-9][0-9]{0,17}):[0-9a-f]{32}\z/';
    private const PAGE_SIZE = 100;
    private const END_OF_SEQUENCE = 'ffffffffffffffffffffffffffffffff';

    public function __construct(
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return ['abandoned_cart.written' => 'trackCarts'];
    }

    public function trackCarts(EntityWrittenEvent $event): void
    {
        $ids = $event->getIds();
        if ($ids === []) {
            return;
        }

        // The foreign key tracks both explicit deletions and Shopware's cart-table cascades.
        try {
            $this->trackRows($ids);
        } catch (Exception $exception) {
            $this->logger->warning('Failed to track an abandoned cart for the removal feed.', [
                'exception' => $exception,
            ]);
        }
    }

    /** @return array{ids: list<string>, cursor: string, hasMore: bool, reset: bool} */
    public function read(string $salesChannelId, string $cursor): array
    {
        [$afterSequence, $afterId] = explode(':', $cursor);
        return $this->connection->transactional(function () use ($salesChannelId, $afterSequence, $afterId): array {
            // Serialize publication so a reader can never advance past an uncommitted removal.
            $state = $this->connection->fetchAssociative(<<<'SQL'
                SELECT last_sequence, (last_polled_at IS NULL
                    OR last_polled_at < UTC_TIMESTAMP(3) - INTERVAL 7 DAY) AS needs_backfill
                FROM mailcampaigns_abandoned_cart_removal_state
                WHERE id = 1 FOR UPDATE
                SQL);
            if ($state === false) {
                throw new \RuntimeException('Abandoned cart removal feed is missing its sequence.');
            }

            $backfill = (bool) $state['needs_backfill'];
            if ($backfill) {
                $this->trackRows(null);
            }

            $sequence = (int) $state['last_sequence'];
            $published = $this->connection->executeStatement(<<<'SQL'
                UPDATE mailcampaigns_abandoned_cart_removal
                SET removal_sequence = ?, removed_at = UTC_TIMESTAMP(3)
                WHERE cart_id IS NULL AND removal_sequence IS NULL
                SQL, [$sequence + 1], [ParameterType::INTEGER]);
            if ($published > 0) {
                ++$sequence;
            }
            $this->connection->executeStatement(<<<'SQL'
                UPDATE mailcampaigns_abandoned_cart_removal_state
                SET last_sequence = ?, last_polled_at = UTC_TIMESTAMP(3)
                WHERE id = 1
                SQL, [$sequence], [ParameterType::INTEGER]);

            $reset = $backfill || (int) $afterSequence > $sequence;
            $after = $reset ? 0 : (int) $afterSequence;
            $id = $reset ? str_repeat('0', 32) : $afterId;
            $rows = $this->connection->fetchAllAssociative(<<<'SQL'
                SELECT LOWER(HEX(id)) AS id, removal_sequence
                FROM mailcampaigns_abandoned_cart_removal
                WHERE sales_channel_id = ?
                  AND (removal_sequence > ? OR (removal_sequence = ? AND id > ?))
                ORDER BY removal_sequence, id
                LIMIT ?
                SQL, [Uuid::fromHexToBytes($salesChannelId), $after, $after, Uuid::fromHexToBytes($id), self::PAGE_SIZE + 1],
                [ParameterType::BINARY, ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::BINARY, ParameterType::INTEGER],
            );

            $this->connection->executeStatement(<<<'SQL'
                DELETE FROM mailcampaigns_abandoned_cart_removal
                WHERE removed_at < UTC_TIMESTAMP(3) - INTERVAL 7 DAY
                SQL);

            $hasMore = count($rows) > self::PAGE_SIZE;
            if ($hasMore) {
                array_pop($rows);
                $last = $rows[array_key_last($rows)];
                $nextCursor = $last['removal_sequence'] . ':' . $last['id'];
            } else {
                $nextCursor = $sequence . ':' . self::END_OF_SEQUENCE;
            }

            return [
                'ids' => array_column($rows, 'id'),
                'cursor' => $nextCursor,
                'hasMore' => $hasMore,
                'reset' => $reset,
            ];
        });
    }

    /** @param list<string>|null $ids */
    private function trackRows(?array $ids): void
    {
        $filter = $ids === null ? '' : <<<'SQL'
            WHERE abandoned.id IN (?) AND EXISTS (
                SELECT 1 FROM mailcampaigns_abandoned_cart_removal_state
                WHERE id = 1 AND last_polled_at >= UTC_TIMESTAMP(3) - INTERVAL 7 DAY
            )
            SQL;

        $this->connection->executeStatement(<<<SQL
            INSERT INTO mailcampaigns_abandoned_cart_removal (id, cart_id, sales_channel_id)
            SELECT abandoned.id, abandoned.id, customer.sales_channel_id
            FROM abandoned_cart AS abandoned
            INNER JOIN customer ON customer.id = abandoned.customer_id
            $filter
            ON DUPLICATE KEY UPDATE
                cart_id = VALUES(cart_id),
                sales_channel_id = VALUES(sales_channel_id),
                removal_sequence = NULL,
                removed_at = NULL
            SQL,
            $ids === null ? [] : [Uuid::fromHexToBytesList($ids)],
            $ids === null ? [] : [ArrayParameterType::STRING],
        );
    }
}
