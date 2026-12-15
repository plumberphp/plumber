<?php

declare(strict_types=1);

use Marketplace\Crypto\Keyring;
use Marketplace\DriverFromEnvironment;
use Marketplace\Order\MarketplaceOrders;
use Plumber\Database\Database;
use Plumber\Database\Error\LockNotAcquired;

require dirname(__DIR__) . '/vendor/autoload.php';

// Run after a new key went first in ENCRYPTION_KEYS and every app instance has it: moves every order onto that key,
// then prints how many orders each key seals. A key that seals none can leave ENCRYPTION_KEYS. Safe while the app
// serves, safe to stop and run again.
$keyring = Keyring::fromEnvironment();
$orders = new MarketplaceOrders(new Database(DriverFromEnvironment::make()), $keyring);

$exit = $orders->rotate()->match(ok: static function (int $moved) use ($keyring): int {
    echo "Moved {$moved} orders to key {$keyring->currentKeyId}.\n";

    return 0;
}, err: static function (LockNotAcquired $_): int {
    fwrite(STDERR, data: "Another rotation is running.\n");

    return 1;
});
foreach ($orders->keyUsage() as $keyId => $count) {
    echo "Key {$keyId}: {$count} orders\n";
}

exit($exit);
