<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace EzSystems\EzPlatformXmlTextFieldTypeBundle\Tests\Command;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use DOMDocument;
use Error;
use eZ\Publish\Core\FieldType\XmlText\Converter\RichText;
use eZ\Publish\Core\FieldType\XmlText\Persistence\Legacy\ContentModelGateway;
use EzSystems\EzPlatformXmlTextFieldTypeBundle\Command\ConvertXmlTextToRichTextCommand;
use EzSystems\EzPlatformXmlTextFieldTypeBundle\Command\ConvertXmlTextToRichTextCommandSubProcess;
use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\FieldTypeRichText\RichText\Validator\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Runs the whole command on the database in DATABASE_URL, or on SQLite in memory.
 */
final class ConvertXmlTextToRichTextCommandTest extends TestCase
{
    private const string STORED = '<?xml version="1.0" encoding="utf-8"?>'
        . '<section xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><paragraph>%s</paragraph></section>';

    private const string UNREADABLE = '<section><paragraph>secret <strong>text</paragraph></section>';

    private Connection $connection;

    private string $directory;

    private string $output = '';

    /** @var string[] */
    private array $errors = [];

    /** @var string[] */
    private array $notes = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/' . uniqid('xmltext_command_', true);
        mkdir($this->directory);
        $url = getenv('DATABASE_URL');
        $this->connection = DriverManager::getConnection(
            $url
                ? (new DsnParser(['mysql' => 'pdo_mysql', 'pgsql' => 'pdo_pgsql']))->parse($url)
                : ['driver' => 'pdo_sqlite', 'memory' => true]
        );
        foreach ([
            'CREATE TEMPORARY TABLE ibexa_content_type (id INTEGER, status INTEGER, identifier TEXT)',
            'CREATE TEMPORARY TABLE ibexa_content_type_field_definition'
                . ' (id INTEGER, status INTEGER, identifier TEXT, data_type_string TEXT, data_text2 TEXT)',
            'CREATE TEMPORARY TABLE ibexa_content_field (id INTEGER, version INTEGER, contentobject_id INTEGER,'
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

        self::assertSame(0, $this->runCommand());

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

        self::assertSame(0, $this->runCommand(['--dry-run' => true]));

        self::assertSame($before, $this->getFields('ezxmltext'));
    }

    public function testMessageSaysWhereToFindAFieldThatDoesNotFitTheSchema(): void
    {
        $this->addField(1, 1, 'a');
        $this->addField(7, 3, 'b <custom name="tag"><paragraph>c</paragraph></custom>');

        self::assertSame(0, $this->runCommand());

        self::assertSame(['a', 'b c'], array_map([$this, 'getText'], $this->getFields()), 'The content is kept');
        $places = preg_grep('/^Field "body" \(#7\) of content item #1007, version 3, language eng-GB /', $this->errors);
        self::assertCount(1, $places, implode("\n", $this->errors));
        self::assertCount(0, preg_grep('/content item #1001/', $this->errors));
    }

    /**
     * @return iterable<string, array{int[]}>
     */
    public static function getPlacesOfUnreadableFields(): iterable
    {
        yield 'after a readable field' => [[2]];
        yield 'the first field' => [[1]];
        yield 'the first field of the second batch' => [[3]];
        yield 'the last field' => [[5]];
        yield 'two fields that follow each other' => [[3, 4]];
        yield 'all fields' => [[1, 2, 3, 4, 5]];
    }

    /**
     * @param int[] $unreadable
     */
    #[DataProvider('getPlacesOfUnreadableFields')]
    public function testUnreadableFieldStaysAsItIs(array $unreadable): void
    {
        $before = [];
        foreach (range(1, 5) as $id) {
            $this->addField($id, 1, 'text ' . $id, in_array($id, $unreadable, true) ? self::UNREADABLE : null);
            $before[$id] = $this->getRow($id, 1);
        }

        $exitCode = $this->runCommand([], 2);

        foreach (range(1, 5) as $id) {
            if (in_array($id, $unreadable, true)) {
                self::assertSame($before[$id], $this->getRow($id, 1), 'Field ' . $id);
                self::assertStringContainsString(
                    sprintf('- Field "body" (#%d) of content item #%d, version 1, language eng-GB: ', $id, 1000 + $id),
                    $this->output
                );
            } else {
                self::assertSame('ibexa_richtext', $this->getRow($id, 1)['data_type_string']);
                self::assertSame('text ' . $id, $this->getText($this->getRow($id, 1)['data_text']));
            }
        }
        self::assertSame(1, $exitCode);
        self::assertStringContainsString(count($unreadable) . ' field(s) could not be converted', $this->output);
        self::assertCount(count($unreadable), preg_grep('/^Not converted, the field is unchanged\. Field "body"/', $this->errors));
    }

    /**
     * @return iterable<string, array{string|false}>
     */
    public static function getUnusableResults(): iterable
    {
        yield 'a result that cannot be read' => [false];
        yield 'nothing' => [''];
        yield 'an empty text' => ['<section xmlns="http://docbook.org/ns/docbook"/>'];
        yield 'broken XML' => ['<section>'];
    }

    #[DataProvider('getUnusableResults')]
    public function testFieldWithoutACompleteResultStaysAsItIs(string|false $result): void
    {
        foreach ([1, 2, 3] as $id) {
            $this->addField($id, 1, 'text ' . $id);
        }
        $before = $this->getRow(2, 1);
        $converter = $this->createStub(RichText::class);
        $converter->method('getErrors')->willReturn([]);
        $converter->method('getCustomTagLog')->willReturn(['inline' => [], 'block' => []]);
        $converter->method('convert')->willReturnCallback(
            static fn (DOMDocument $document) => $document->textContent === 'text 2'
                ? $result
                : '<section xmlns="http://docbook.org/ns/docbook"><para>' . $document->textContent . '</para></section>'
        );

        self::assertSame(1, $this->runCommand([], 1000, $converter));

        self::assertSame($before, $this->getRow(2, 1));
        self::assertSame(['text 1', 'text 3'], array_map([$this, 'getText'], $this->getFields()));
        self::assertStringContainsString('(#2) of content item #1002, version 1, language eng-GB: ', $this->output);
    }

    public function testFieldWithoutTextBecomesAnEmptyRichText(): void
    {
        $this->addField(1, 1, '', '');
        $this->addField(2, 1, '');

        self::assertSame(0, $this->runCommand());
        self::assertSame(['', ''], array_map([$this, 'getText'], $this->getFields()));
    }

    public function testNextRunConvertsACorrectedField(): void
    {
        $this->addField(1, 1, 'a');
        $this->addField(2, 1, '', self::UNREADABLE);
        self::assertSame(1, $this->runCommand());
        $converted = $this->getRow(1, 1);

        // The content type is rich text already
        self::assertSame(1, $this->runCommand(), 'Still unreadable');
        $this->connection->update('ibexa_content_field', ['data_text' => sprintf(self::STORED, 'b')], ['id' => 2]);
        self::assertSame(0, $this->runCommand());

        self::assertSame($converted, $this->getRow(1, 1), 'A converted field is not converted again');
        self::assertSame(['a', 'b'], array_map([$this, 'getText'], $this->getFields()));
        self::assertSame(0, $this->runCommand(['--count' => true]));
        self::assertStringContainsString('0 field(s) are still ezxmltext', $this->output);
    }

    public function testRunThatWasStoppedIsFinishedByTheNextOne(): void
    {
        $before = [];
        foreach (range(1, 5) as $id) {
            $this->addField($id, 1, 'text ' . $id);
            $before[$id] = $this->getRow($id, 1);
        }
        $real = $this->createConverter();
        $converter = $this->createStub(RichText::class);
        $converter->method('getErrors')->willReturn([]);
        $converter->method('getCustomTagLog')->willReturn(['inline' => [], 'block' => []]);
        $converter->method('convert')->willReturnCallback(
            static fn (DOMDocument $document) => $document->textContent === 'text 4'
                ? throw new Error('stopped')
                : $real->convert($document)
        );

        try {
            $this->runCommand([], 2, $converter);
            self::fail('The run was not stopped');
        } catch (Error $e) {
            self::assertSame('stopped', $e->getMessage());
        }
        self::assertSame(['text 1', 'text 2', 'text 3'], array_map([$this, 'getText'], $this->getFields()));
        self::assertSame([$before[4], $before[5]], [$this->getRow(4, 1), $this->getRow(5, 1)]);

        self::assertSame(0, $this->runCommand([], 2));
        self::assertSame(
            ['text 1', 'text 2', 'text 3', 'text 4', 'text 5'],
            array_map([$this, 'getText'], $this->getFields())
        );
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function getBatchSizes(): iterable
    {
        foreach ([1, 2, 3, 7, 20, 21] as $size) {
            yield (string)$size => [$size];
        }
    }

    /**
     * All versions of a content item share the ids of their fields.
     */
    #[DataProvider('getBatchSizes')]
    public function testEveryVersionIsConvertedOnce(int $batchSize): void
    {
        $texts = $this->addVersions();

        self::assertSame(0, $this->runCommand([], $batchSize));

        self::assertSame([], $this->getFields('ezxmltext'));
        self::assertSame($texts, array_map([$this, 'getText'], $this->getFields()));
        self::assertCount(count($texts), preg_grep('/^Converted ezxmltext field /', $this->notes));
    }

    public function testSubProcessConvertsItsFieldsOnly(): void
    {
        $this->addVersions();
        $before = $this->getRow(2, 4);

        $this->runCommand(
            ['--after-id' => '1', '--after-version' => '2', '--last-id' => '2', '--last-version' => '3'],
            1000,
            null,
            ConvertXmlTextToRichTextCommandSubProcess::class
        );

        self::assertSame(
            ['text 1-3', 'text 1-4', 'text 1-5', 'text 2-1', 'text 2-2', 'text 2-3'],
            array_map([$this, 'getText'], $this->getFields())
        );
        self::assertSame($before, $this->getRow(2, 4));
    }

    #[DataProvider('getBatchSizes')]
    public function testEmbeddedImagesOfAllFieldsAreCorrected(int $batchSize): void
    {
        $this->addVersions();
        $this->connection->executeStatement("UPDATE ibexa_content_field SET data_type_string = 'ibexa_richtext'");
        $converter = $this->createStub(RichText::class);
        $converter->method('tagEmbeddedImages')->willReturnCallback(static function (DOMDocument $document): int {
            $document->documentElement->setAttribute('corrected', $document->documentElement->getAttribute('corrected') . 'x');

            return 1;
        });

        self::assertSame(0, $this->runCommand(['--fix-embedded-images-only' => true], $batchSize, $converter));

        $fields = $this->getFields();
        self::assertCount(20, $fields);
        self::assertCount(20, preg_grep('/ corrected="x"/', $fields));
    }

    public function testCountIncludesAllVersions(): void
    {
        $this->addVersions();
        $before = $this->getFields('ezxmltext');

        self::assertSame(0, $this->runCommand(['--count' => true]));

        self::assertStringContainsString('20 field(s) are still ezxmltext', $this->output);
        self::assertSame($before, $this->getFields('ezxmltext'));
    }

    public function testUnreadableFieldIsExportedAsItIs(): void
    {
        $this->addField(3, 2, '', self::UNREADABLE);

        self::assertSame(1, $this->runCommand(['--export-dir' => $this->directory . '/export']));

        self::assertStringEqualsFile($this->directory . '/export/ezxmltext_1003_3_2_eng-GB.xml', self::UNREADABLE);
    }

    /**
     * Four fields in five versions, stored in another order than the one they are read in.
     *
     * @return string[]
     */
    private function addVersions(): array
    {
        $texts = [];
        foreach ([4, 2, 5, 1, 3] as $version) {
            foreach ([3, 1, 4, 2] as $id) {
                $texts[$id . '-' . $version] = 'text ' . $id . '-' . $version;
                $this->addField($id, $version, 'text ' . $id . '-' . $version);
            }
        }
        ksort($texts);

        return array_values($texts);
    }

    private function addField(int $id, int $version, string $content, ?string $stored = null): void
    {
        $this->connection->insert('ibexa_content_field', [
            'id' => $id,
            'version' => $version,
            'contentobject_id' => 1000 + $id,
            'content_type_field_definition_id' => 120,
            'language_code' => 'eng-GB',
            'data_type_string' => 'ezxmltext',
            'data_text' => $stored ?? sprintf(self::STORED, $content),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function getRow(int $id, int $version): array
    {
        return (array)$this->connection->fetchAssociative(
            'SELECT * FROM ibexa_content_field WHERE id = ? AND version = ?',
            [$id, $version]
        );
    }

    private function createConverter(): RichText
    {
        $schema = dirname((string)(new ReflectionClass(Validator::class))->getFileName(), 4)
            . '/bundle/Resources/richtext/schemas/docbook/ezpublish.rng';

        return new RichText(null, $this->createLogger(), new Validator([$schema]));
    }

    private function createLogger(): AbstractLogger
    {
        return new class($this->errors, $this->notes) extends AbstractLogger {
            /**
             * @param string[] $errors
             * @param string[] $notes
             */
            public function __construct(private array &$errors, private array &$notes)
            {
            }

            public function log($level, $message, array $context = []): void
            {
                if ($level === LogLevel::ERROR) {
                    $this->errors[] = (string)$message;
                } else {
                    $this->notes[] = (string)$message;
                }
            }
        };
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runCommand(
        array $options = [],
        int $batchSize = 1000,
        ?RichText $converter = null,
        string $class = ConvertXmlTextToRichTextCommand::class
    ): int {
        $arguments = [
            $this->createStub(Repository::class),
            new ContentModelGateway($this->connection),
            $converter ?? $this->createConverter(),
            $this->directory,
            $this->createLogger(),
        ];
        $command = new $class(...$arguments);
        (new ReflectionProperty(ConvertXmlTextToRichTextCommand::class, 'batchSize'))->setValue($command, $batchSize);
        if ($class === ConvertXmlTextToRichTextCommand::class) {
            $options += ['--no-progress' => true];
        }

        // As without debug mode: PHP warns about unreadable XML and goes on
        $useErrors = libxml_use_internal_errors(true);
        try {
            $tester = new CommandTester($command);
            $exitCode = $tester->execute($options);
            $this->output = $tester->getDisplay(true);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($useErrors);
        }

        return $exitCode;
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
