<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use MailCampaigns\AbandonedCart\Core\Checkout\AbandonedCart\AbandonedCartRemovalFeed;
use MailCampaigns\AbandonedCart\Migration\Migration1725548117CreateAbandonedCartTable;
use MailCampaigns\AbandonedCart\Migration\Migration1745841283AddCartForeignKey;
use MailCampaigns\AbandonedCart\Migration\Migration1796641200TrackAbandonedCartRemovals;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\Uuid\Uuid;

$autoload = require $argv[1] ?? dirname(__DIR__) . '/vendor/autoload.php';
$autoload->addPsr4('MailCampaigns\\AbandonedCart\\', dirname(__DIR__) . '/src');
if (isset($argv[2])) {
    $autoload->addPsr4('Shopware\\Core\\', $argv[2]);
}

$database = getenv('CART_FEED_TEST_DATABASE') ?: '';
if (!preg_match('/\Acart_feed_fixture(?:_[a-z0-9]+)?\z/', $database)) {
    throw new RuntimeException('Run this test against an empty cart_feed_fixture database.');
}
$connection = DriverManager::getConnection([
    'driver' => 'pdo_mysql',
    'host' => '127.0.0.1',
    'port' => (int) (getenv('CART_FEED_TEST_PORT') ?: '3306'),
    'dbname' => $database,
    'user' => getenv('CART_FEED_TEST_USER') ?: 'root',
    'password' => getenv('CART_FEED_TEST_PASSWORD'),
]);
$connection->executeStatement(
    'CREATE TABLE customer (id BINARY(16) PRIMARY KEY, sales_channel_id BINARY(16) NOT NULL) ENGINE=InnoDB'
);
$connection->executeStatement(
    'CREATE TABLE cart (token VARCHAR(50) COLLATE utf8mb4_unicode_ci PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
);
(new Migration1725548117CreateAbandonedCartTable())->update($connection);
(new Migration1745841283AddCartForeignKey())->update($connection);

$channel = str_repeat('a', 32);
$otherChannel = str_repeat('b', 32);
$customer = random_bytes(16);
$otherCustomer = random_bytes(16);
$connection->insert('customer', ['id' => $customer, 'sales_channel_id' => Uuid::fromHexToBytes($channel)]);
$connection->insert('customer', ['id' => $otherCustomer, 'sales_channel_id' => Uuid::fromHexToBytes($otherChannel)]);
$createCart = static function (int $number, string $owner) use ($connection): string {
    $id = sprintf('%032x', $number);
    $connection->insert('cart', ['token' => $id]);
    $connection->insert('abandoned_cart', [
        'id' => Uuid::fromHexToBytes($id),
        'cart_token' => $id,
        'price' => 10,
        'customer_id' => $owner,
        'created_at' => '2026-12-03 12:00:00',
    ]);

    return $id;
};

$existing = $createCart(1, $customer);
$otherCart = $createCart(2, $otherCustomer);
(new Migration1796641200TrackAbandonedCartRemovals())->update($connection);
$feed = new AbandonedCartRemovalFeed($connection, new NullLogger());
$check = static function (bool $result, string $message): void {
    if (!$result) {
        throw new RuntimeException($message);
    }
};
$beforeActivation = $createCart(3, $customer);
$feed->trackCarts(new EntityWrittenEvent('abandoned_cart', [
    new EntityWriteResult($beforeActivation, [], 'abandoned_cart', EntityWriteResult::OPERATION_INSERT),
], Context::createDefaultContext(), []));
$check(
    (int) $connection->fetchOne('SELECT COUNT(*) FROM mailcampaigns_abandoned_cart_removal') === 0,
    'The plugin must not accumulate a removal history for older middleware.'
);
$connection->delete('cart', ['token' => $beforeActivation]);
$start = $feed->read($channel, AbandonedCartRemovalFeed::INITIAL_CURSOR);
$check($start['reset'] && $start['ids'] === [], 'The first read must ask for a baseline reconciliation.');

$connection->delete('cart', ['token' => $existing]);
$connection->delete('abandoned_cart', ['id' => Uuid::fromHexToBytes($otherCart)]);
$first = $feed->read($channel, $start['cursor']);
$check($first['ids'] === [$existing], 'The cart cascade must publish only removals in the requested channel.');
$check($feed->read($otherChannel, $start['cursor'])['ids'] === [$otherCart], 'The other channel must get its own explicit deletion.');

$newIds = [];
foreach (range(10, 112) as $number) {
    $newIds[] = $createCart($number, $customer);
}
$results = array_map(
    static fn (string $id): EntityWriteResult => new EntityWriteResult($id, [], 'abandoned_cart', EntityWriteResult::OPERATION_INSERT),
    $newIds,
);
$feed->trackCarts(new EntityWrittenEvent('abandoned_cart', $results, Context::createDefaultContext(), []));
foreach ($newIds as $id) {
    $connection->delete('cart', ['token' => $id]);
}

$second = $feed->read($channel, $first['cursor']);
$third = $feed->read($channel, $second['cursor']);
$check($second['hasMore'] && count($second['ids']) === 100, 'The first page should contain 100 removals.');
$check(!$third['hasMore'] && [...$second['ids'], ...$third['ids']] === $newIds, 'Pagination must preserve all removals in a shared sequence.');
$check($feed->read($channel, $third['cursor'])['ids'] === [], 'An unchanged feed must return no removals.');
$check($feed->read($channel, '999:' . str_repeat('f', 32))['reset'], 'A restored database must tell consumers when its sequence moved back.');

echo "Abandoned cart removal feed passed migration, direct deletion, cascade, channel, pagination, and reset checks.\n";
