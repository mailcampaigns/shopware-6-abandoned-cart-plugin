<?php

declare(strict_types=1);

namespace MailCampaigns\AbandonedCart\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

final class Migration1796641200TrackAbandonedCartRemovals extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1796641200;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS mailcampaigns_abandoned_cart_removal (
                id BINARY(16) NOT NULL,
                cart_id BINARY(16) NULL,
                sales_channel_id BINARY(16) NOT NULL,
                removal_sequence BIGINT UNSIGNED NULL,
                removed_at DATETIME(3) NULL,
                PRIMARY KEY (id),
                KEY idx_mc_cart_removal_feed (sales_channel_id, removal_sequence, id),
                KEY idx_mc_cart_removal_retention (removed_at),
                KEY idx_mc_cart_removal_pending (cart_id, removal_sequence),
                CONSTRAINT fk_mc_cart_removal_cart FOREIGN KEY (cart_id)
                    REFERENCES abandoned_cart (id) ON DELETE SET NULL
            ) ENGINE=InnoDB
            SQL);
        $connection->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS mailcampaigns_abandoned_cart_removal_state (
                id TINYINT UNSIGNED NOT NULL,
                last_sequence BIGINT UNSIGNED NOT NULL DEFAULT 0,
                last_polled_at DATETIME(3) NULL,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB
            SQL);
        $connection->executeStatement(
            'INSERT IGNORE INTO mailcampaigns_abandoned_cart_removal_state (id) VALUES (1)'
        );
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
