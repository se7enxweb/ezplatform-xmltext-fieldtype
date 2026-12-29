<?php

/**
 * @copyright Copyright (C) eZ Systems AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace EzSystems\EzPlatformXmlTextFieldType\Tests\FieldType\Persistence\Legacy;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\TestCase;

/**
 * Runs on the database in DATABASE_URL, or on SQLite in memory.
 */
abstract class DatabaseTestCase extends TestCase
{
    protected Connection $connection;

    protected function setUp(): void
    {
        $url = getenv('DATABASE_URL');
        $this->connection = DriverManager::getConnection(
            $url
                ? (new DsnParser(['mysql' => 'pdo_mysql', 'pgsql' => 'pdo_pgsql']))->parse($url)
                : ['driver' => 'pdo_sqlite', 'memory' => true]
        );
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    /**
     * Creates the tables of a fixture and fills them.
     */
    protected function insertDatabaseFixture(string $file): void
    {
        foreach (require $file as $table => $rows) {
            $columns = [];
            foreach (array_keys(reset($rows)) as $column) {
                $values = array_filter(array_column($rows, $column), static fn ($value): bool => $value !== null);
                $isNumber = $values === array_filter($values, 'is_numeric');
                $columns[] = $column . ($isNumber ? ' INTEGER' : ' TEXT');
            }

            $this->connection->executeStatement(
                'CREATE TEMPORARY TABLE ' . $table . ' (' . implode(', ', $columns) . ')'
            );
            foreach ($rows as $row) {
                $this->connection->insert($table, $row);
            }
        }
    }
}
