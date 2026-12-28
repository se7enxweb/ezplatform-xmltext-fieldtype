<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
namespace EzSystems\EzPlatformXmlTextFieldType\Tests\FieldType\Storage;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use eZ\Publish\Core\FieldType\XmlText\XmlTextStorage\Gateway\DoctrineStorage;
use Ibexa\Contracts\Core\Persistence\Content\Field;
use Ibexa\Contracts\Core\Persistence\Content\FieldValue;
use Ibexa\Contracts\Core\Persistence\Content\VersionInfo;
use Ibexa\Core\FieldType\Url\UrlStorage\Gateway\DoctrineStorage as UrlGateway;
use PHPUnit\Framework\TestCase;

/**
 * The rows that say which URLs a version of a text uses.
 *
 * Runs on the database in DATABASE_URL, or on SQLite in memory.
 */
class UrlLinksTest extends TestCase
{
    /** @var \Doctrine\DBAL\Connection */
    private $connection;

    /** @var \eZ\Publish\Core\FieldType\XmlText\XmlTextStorage\Gateway\DoctrineStorage */
    private $gateway;

    protected function setUp(): void
    {
        $url = getenv('DATABASE_URL');
        $this->connection = DriverManager::getConnection($url ? (new DsnParser(['mysql' => 'pdo_mysql', 'pgsql' => 'pdo_pgsql']))->parse($url) : ['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TEMPORARY TABLE ibexa_url (id INTEGER, url TEXT)');
        $this->connection->executeStatement(
            'CREATE TEMPORARY TABLE ibexa_url_content_link'
            . ' (contentobject_attribute_id INTEGER, contentobject_attribute_version INTEGER, url_id INTEGER)'
        );
        foreach ([11 => '/one', 12 => '/two', 13 => '/three'] as $id => $path) {
            $this->connection->insert('ibexa_url', ['id' => $id, 'url' => $path]);
        }
        // the earlier version uses all of them
        foreach ([11, 12, 13] as $id) {
            $this->connection->insert(
                'ibexa_url_content_link',
                ['contentobject_attribute_id' => 5, 'contentobject_attribute_version' => 1, 'url_id' => $id]
            );
        }
        $this->gateway = new DoctrineStorage($this->connection, new UrlGateway($this->connection));
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testStoringAgainAddsNoRow(): void
    {
        $text = '<section><paragraph><link url="/one">a</link><link url="/two">b</link><link url="/one">c</link></paragraph></section>';
        $this->store($text);
        $this->store($text);
        $stored = $this->store($text);

        self::assertStringContainsString('<link url_id="11">a</link><link url_id="12">b</link><link url_id="11">c</link>', $stored);
        self::assertSame([11, 12], $this->getLinks(2));
        self::assertSame([11, 12, 13], $this->getLinks(1));
    }

    public function testRemovedLinkIsUnlinked(): void
    {
        $this->store('<section><paragraph><link url="/one">a</link><link url="/two">b</link></paragraph></section>');
        $this->store('<section><paragraph><link url="/two">b</link><link url="/three">c</link></paragraph></section>');

        self::assertSame([12, 13], $this->getLinks(2));

        $this->store('<section><paragraph>no link</paragraph></section>');

        self::assertSame([], $this->getLinks(2));
        self::assertSame([11, 12, 13], $this->getLinks(1));
    }

    public function testEmptiedTextHasNoLinks(): void
    {
        $this->store('<section><paragraph><link url="/one">a</link></paragraph></section>');
        $this->store(null);

        self::assertSame([], $this->getLinks(2));
        self::assertSame([11, 12, 13], $this->getLinks(1));
    }

    /**
     * An enhanced link stored by Exponential has the id of its URL in its own data and no row in ibexa_url_content_link.
     */
    public function testUrlOfAnotherFieldWithoutLinkIsKept(): void
    {
        $this->connection->insert('ibexa_url', ['id' => 14, 'url' => '/shared']);
        $enhancedLink = ['type' => 'external', 'id' => 14];

        $this->store('<section><paragraph><link url="/shared">a</link></paragraph></section>');
        self::assertSame([14], $this->getLinks(2));

        $this->store('<section><paragraph>no link</paragraph></section>');
        self::assertSame([], $this->getLinks(2));
        self::assertSame('/shared', $this->connection->fetchOne('SELECT url FROM ibexa_url WHERE id = ?', [$enhancedLink['id']]));

        $this->store('<section><paragraph><link url="/shared">a</link></paragraph></section>');
        $this->store(null);
        self::assertSame([], $this->getLinks(2));
        self::assertSame('/shared', $this->connection->fetchOne('SELECT url FROM ibexa_url WHERE id = ?', [$enhancedLink['id']]));
    }

    /**
     * Exponential keeps the id of a URL in the text even when the URL itself is gone.
     */
    public function testLinkToUnknownUrlIsKept(): void
    {
        $this->connection->insert(
            'ibexa_url_content_link',
            ['contentobject_attribute_id' => 5, 'contentobject_attribute_version' => 2, 'url_id' => 99]
        );

        $stored = $this->store('<section><paragraph><link url_id="99">a</link><link url="/one">b</link></paragraph></section>');

        self::assertStringContainsString('<link url_id="99">a</link>', $stored);
        self::assertSame([11, 99], $this->getLinks(2));
    }

    /**
     * Exponential keeps the remote ID in a text it imported.
     */
    public function testRemoteIdsAreRead(): void
    {
        $this->connection->executeStatement('CREATE TEMPORARY TABLE ibexa_content (id INTEGER, remote_id VARCHAR(100))');
        $this->connection->executeStatement('CREATE TEMPORARY TABLE ibexa_content_tree (node_id INTEGER, remote_id VARCHAR(100))');
        $this->connection->insert('ibexa_content', ['id' => 55, 'remote_id' => 'a1']);
        $this->connection->insert('ibexa_content_tree', ['node_id' => 57, 'remote_id' => 'n1']);
        $text = '<section><embed object_remote_id="a1"/><link node_remote_id="n1">text</link><embed object_remote_id="a2"/></section>';
        $field = new Field(['id' => 5, 'value' => new FieldValue(['data' => $text])]);

        $this->gateway->getFieldData($field);

        self::assertStringContainsString(
            '<embed object_id="55"/><link node_id="57">text</link><embed object_remote_id="a2"/>',
            $field->value->data
        );
    }

    private function store(?string $xml): ?string
    {
        $field = new Field(['id' => 5, 'value' => new FieldValue(['data' => $xml])]);
        $this->gateway->storeFieldData(new VersionInfo(['versionNo' => 2]), $field);

        return $field->value->data;
    }

    /**
     * @return int[]
     */
    private function getLinks(int $versionNo): array
    {
        return array_map('intval', $this->connection->fetchFirstColumn(
            'SELECT url_id FROM ibexa_url_content_link WHERE contentobject_attribute_id = 5'
            . ' AND contentobject_attribute_version = ? ORDER BY url_id',
            [$versionNo]
        ));
    }
}
