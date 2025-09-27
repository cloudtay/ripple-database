<?php declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Ripple\Database\PDOPool;
use Ripple\Sync\Channel;

use function Co\go;

$dsn = "mysql:host=127.0.0.1;port=3306;dbname=test_db;charset=utf8mb4";
$pdo = new PDOPool($dsn, 'root', '123456', [
    'pool_max' => 10,
    'pool_min' => 2
]);

$channel = new Channel(10);
for ($i = 0; $i < 10; $i++) {
    go(function () use ($pdo, $channel) {
        $result = $pdo->query("SELECT SLEEP(1);");
        $channel->send($result);
    });
}

while ($result = $channel->receive()) {
    echo \json_encode($result->fetch(), \JSON_UNESCAPED_UNICODE) . \PHP_EOL;
}
