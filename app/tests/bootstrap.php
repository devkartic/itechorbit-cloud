<?php

require dirname(__DIR__).'/vendor/autoload.php';

// RefreshDatabase may rebuild tables: refuse every ordinary application database.
$connection = getenv('DB_CONNECTION') ?: ($_ENV['DB_CONNECTION'] ?? '');
$database = getenv('DB_DATABASE') ?: ($_ENV['DB_DATABASE'] ?? '');
$username = getenv('DB_USERNAME') ?: ($_ENV['DB_USERNAME'] ?? '');
if ($connection !== 'mariadb' || ! preg_match('/^itoc_test_[a-f0-9]{12}$/D', $database) || $username !== $database) {
    throw new RuntimeException('Run python3 scripts/maintenance/test-mariadb.py --apply from the workspace root. Tests require a fresh isolated MariaDB account and schema.');
}
