<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace EzSystems\EzPlatformXmlTextFieldTypeBundle\Tests\Command;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use DOMDocument;
use eZ\Publish\Core\FieldType\XmlText\Converter\RichText;
use eZ\Publish\Core\FieldType\XmlText\Persistence\Legacy\ContentModelGateway;
use EzSystems\EzPlatformXmlTextFieldTypeBundle\Command\ConvertXmlTextToRichTextCommand;
use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\FieldTypeRichText\RichText\Validator\Validator;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use ReflectionClass;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Runs the whole command on a database in memory.
 */
final class ConvertXmlTextToRichTextCommandTest extends TestCase
{
    private const string STORED = '<?xml version="1.0" encoding="utf-8"?>'
        . '<section xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><paragraph>%s</paragraph></section>';

    private Connection $connection;

    /** @var string[] */
    private array $errors = [];

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach ([
            'CREATE TABLE ibexa_content_type (id INTEGER, status INTEGER, identifier TEXT)',
            'CREATE TABLE ibexa_content_type_field_definition'
                . ' (id INTEGER, status INTEGER, identifier TEXT, data_type_string TEXT, data_text2 TEXT)',
            'CREATE TABLE ibexa_content_field (id INTEGER, version INTEGER, contentobject_id INTEGER,'
                . ' content_type_field_definition_id INTEGER, language_code TEXT, data_type_string TEXT, data_text TEXT)',
            "INSERT INTO ibexa_content_type VALUES (5, 0, 'image')",
            "INSERT INTO ibexa_content_type_field_definition VALUES (120, 0, 'body', 'ezxmltext', '')",
        ] as $sql) {
            $this->connection->executeStatement($sql);
        }
    }

    public function testStoredFieldsBecomeRichText(): void
    {
        $this->addField(1, 1, 'a <strong>b</strong>');
        $this->addField(1, 2, 'c <custom name="tag"><strong>d</strong></custom>');
        $this->addField(2, 1, 'e');

        $this->runCommand();

        self::assertSame(['a b', 'c d', 'e'], array_map([$this, 'getText'], $this->getFields()));
        self::assertSame(
            ['ibexa_richtext'],
            $this->connection->fetchFirstColumn('SELECT data_type_string FROM ibexa_content_type_field_definition')
        );
        self::assertSame([], $this->errors);
    }

    public function testNothingIsChangedInADryRun(): void
    {
        $this->addField(1, 1, 'a');
        $before = $this->getFields('ezxmltext');

        $this->runCommand(['--dry-run' => true]);

        self::assertSame($before, $this->getFields('ezxmltext'));
    }

    public function testMessageSaysWhereToFindAFieldThatDoesNotFitTheSchema(): void
    {
        $this->addField(1, 1, 'a');
        $this->addField(7, 3, 'b <custom name="tag"><paragraph>c</paragraph></custom>');

        $this->runCommand();

        self::assertSame(['a', 'b c'], array_map([$this, 'getText'], $this->getFields()), 'The content is kept');
        $places = preg_grep('/^Field "body" \(#7\) of content item #1007, version 3, language eng-GB /', $this->errors);
        self::assertCount(1, $places, implode("\n", $this->errors));
        self::assertCount(0, preg_grep('/content item #1001/', $this->errors));
    }

    private function addField(int $id, int $version, string $content): void
    {
        $this->connection->insert('ibexa_content_field', [
            'id' => $id,
            'version' => $version,
            'contentobject_id' => 1000 + $id,
            'content_type_field_definition_id' => 120,
            'language_code' => 'eng-GB',
            'data_type_string' => 'ezxmltext',
            'data_text' => sprintf(self::STORED, $content),
        ]);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runCommand(array $options = []): void
    {
        $schema = dirname((string)(new ReflectionClass(Validator::class))->getFileName(), 4)
            . '/bundle/Resources/richtext/schemas/docbook/ezpublish.rng';
        $logger = new class($this->errors) extends AbstractLogger {
            /** @param string[] $errors */
            public function __construct(private array &$errors)
            {
            }

            public function log($level, $message, array $context = []): void
            {
                if ($level === LogLevel::ERROR) {
                    $this->errors[] = (string)$message;
                }
            }
        };
        $command = new ConvertXmlTextToRichTextCommand(
            $this->createStub(Repository::class),
            new ContentModelGateway($this->connection),
            new RichText(null, $logger, new Validator([$schema])),
            sys_get_temp_dir(),
            $logger
        );

        self::assertSame(0, (new CommandTester($command))->execute($options + ['--no-progress' => true]));
    }

    /**
     * @return string[]
     */
    private function getFields(string $type = 'ibexa_richtext'): array
    {
        return $this->connection->fetchFirstColumn(
            'SELECT data_text FROM ibexa_content_field WHERE data_type_string = ? ORDER BY id, version',
            [$type]
        );
    }

    private function getText(string $xml): string
    {
        $document = new DOMDocument();
        $document->preserveWhiteSpace = false;
        self::assertTrue($document->loadXML($xml));
        self::assertSame('http://docbook.org/ns/docbook', $document->documentElement->namespaceURI);

        return $document->textContent;
    }
}
