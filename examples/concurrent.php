<?php declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Ripple\Database\PDO as RipplePDO;
use Ripple\Sync\WaitGroup;

use function Co\go;

$dsn = "mysql:host=127.0.0.1;port=3306;dbname=test_db;charset=utf8mb4";
$waitGroup = new WaitGroup();

for ($i = 1; $i <= 5; $i++) {
    $waitGroup->add(1);

    go(function () use ($dsn, $i, $waitGroup) {
        $pdo = new RipplePDO($dsn, 'root', '123456');

        $pdo->exec("CREATE TABLE IF NOT EXISTS tasks (
                id INT AUTO_INCREMENT PRIMARY KEY,
                task_name VARCHAR(100),
                status VARCHAR(20)
            )");

        $stmt = $pdo->prepare("INSERT INTO tasks (task_name, status) VALUES (?, ?)");
        $stmt->execute(["Task $i", "completed"]);

        $result = $pdo->query("SELECT COUNT(*) as count FROM tasks")->fetch();
        echo "Worker $i: {$result['count']} tasks\n";

        $waitGroup->done();
    });
}

$waitGroup->wait();
