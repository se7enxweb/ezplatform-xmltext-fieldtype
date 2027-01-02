<?php

/**
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
namespace EzSystems\EzPlatformXmlTextFieldTypeBundle\Tests\Command;

use Doctrine\DBAL\DriverManager;
use DOMDocument;
use eZ\Publish\Core\FieldType\XmlText\Converter\RichText;
use eZ\Publish\Core\FieldType\XmlText\Persistence\Legacy\ContentModelGateway;
use EzSystems\EzPlatformXmlTextFieldTypeBundle\Command\ConvertXmlTextToRichTextCommand;
use Ibexa\Contracts\Core\Repository\Repository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The option --check lists custom tags to look at and changes nothing. It and --fix-embedded-images-only read the
 * fields of rich text by both names.
 */
class CheckOptionTest extends TestCase
{
    const VALUES = '<ezconfig><ezvalue key="title">A title</ezvalue></ezconfig>';

    private $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement(
            'CREATE TABLE ibexa_content_field (id INTEGER, version INTEGER, contentobject_id INTEGER,'
            . ' language_code TEXT, data_type_string TEXT, data_text TEXT)'
        );
        $this->addField(1, 1, '<eztemplate name="whole"><ezcontent><para>Text</para></ezcontent>' . self::VALUES . '</eztemplate>');
        $this->addField(2, 1, '<eztemplate name="emptied"><ezcontent/>' . self::VALUES . '</eztemplate>');
        $this->addField(2, 2, '<eztemplate name="emptied">' . self::VALUES . '</eztemplate>');
        $this->addField(3, 1, '<para><eztemplateinline name="inlined"><ezcontent><para>secret</para></ezcontent>' . self::VALUES . '</eztemplateinline></para>');
        $this->addField(4, 1, '<eztemplate name="plain"><ezcontent/></eztemplate>');
        $this->addField(5, 1, '<para>broken');
        $this->addField(6, 1, '<eztemplate name="other"><ezcontent/>' . self::VALUES . '</eztemplate>', 'ezxmltext');
    }

    public function testTagsToLookAtAreListed()
    {
        $before = $this->getFields();

        list($exitCode, $output) = $this->runCheck();

        self::assertSame(0, $exitCode);
        self::assertSame($before, $this->getFields());
        self::assertStringContainsString('6 field(s) with rich text were read. Nothing was changed.', $output);
        self::assertStringContainsString('1 of them could not be read as XML', $output);
        self::assertStringContainsString('3 field(s) have custom tags to look at:', $output);
        $empty = '- Content item #1002, version %d, language eng-GB, field #2: tags with values, but without content: emptied';
        self::assertStringContainsString(sprintf($empty, 1), $output);
        self::assertStringContainsString(sprintf($empty, 2), $output);
        self::assertStringContainsString('- Content item #1003, version 1, language eng-GB, field #3: inline tags with paragraphs: inlined', $output);
        self::assertStringContainsString('This is a list to look at, not a list of faults.', $output);
        self::assertStringNotContainsString('secret', $output);
        foreach (['whole', 'plain', 'other'] as $name) {
            self::assertStringNotContainsString($name, $output);
        }
    }

    #[DataProvider('getNamesOfRichText')]
    public function testFieldsAreCheckedByBothNames(array $names)
    {
        $this->addFieldsOf($names);
        $before = $this->getFields();

        list($exitCode, $output) = $this->runCheck();

        self::assertSame(0, $exitCode);
        self::assertSame($before, $this->getFields());
        self::assertStringContainsString(\count($names) . ' field(s) with rich text were read.', $output);
        self::assertStringContainsString(\count($names) . ' field(s) have custom tags to look at:', $output);
        foreach ($names as $name) {
            self::assertSame(1, substr_count($output, 'but without content: tag_' . $name), $output);
        }
    }

    #[DataProvider('getNamesOfRichText')]
    public function testImagesAreTaggedByBothNames(array $names)
    {
        $this->addFieldsOf($names);
        $this->connection->executeStatement('CREATE TABLE ibexa_content_type (id INTEGER, identifier TEXT)');
        $this->connection->insert('ibexa_content_type', ['id' => 5, 'identifier' => 'image']);
        $definitions = $this->connection->fetchAllAssociative('SELECT * FROM ibexa_content_type_field_definition');

        foreach ([['--test-content-object' => 1000 + \count($names)], []] as $options) {
            $before = $this->getFields();
            list($exitCode, $output) = $this->runCommand($options + ['--fix-embedded-images-only' => true, '--no-progress' => true]);

            self::assertSame(0, $exitCode);
            $tagged = $options === [] ? \count($names) : 1;
            self::assertStringContainsString("Updated ezembed tags in $tagged field(s)", $output);
            $after = $this->getFields();
            self::assertSame(array_column($before, 'data_type_string'), array_column($after, 'data_type_string'));
            self::assertCount($tagged, array_diff(array_column($after, 'data_text'), array_column($before, 'data_text')));
            $this->connection->executeStatement("UPDATE ibexa_content_field SET data_text = replace(data_text, '<tagged/>', '')");
        }
        self::assertSame($definitions, $this->connection->fetchAllAssociative('SELECT * FROM ibexa_content_type_field_definition'));
    }

    public static function getNamesOfRichText(): iterable
    {
        yield 'old name' => [['ezrichtext']];
        yield 'new name' => [['ibexa_richtext']];
        yield 'both names' => [['ezrichtext', 'ibexa_richtext']];
    }

    /**
     * One field for each name, and a definition with the same name. A field of XML text is not read.
     */
    private function addFieldsOf(array $names)
    {
        $this->connection->executeStatement('DELETE FROM ibexa_content_field');
        $this->connection->executeStatement('CREATE TABLE ibexa_content_type_field_definition (id INTEGER, data_type_string TEXT)');
        foreach ($names as $number => $name) {
            $this->addField($number + 1, 1, '<eztemplate name="tag_' . $name . '"><ezcontent/>' . self::VALUES . '</eztemplate>', $name);
            $this->connection->insert('ibexa_content_type_field_definition', ['id' => $number + 1, 'data_type_string' => $name]);
        }
        $this->addField(9, 1, '<eztemplate name="other"><ezcontent/>' . self::VALUES . '</eztemplate>', 'ezxmltext');
    }

    private function addField($id, $version, $text, $type = 'ibexa_richtext')
    {
        $this->connection->insert('ibexa_content_field', [
            'id' => $id,
            'version' => $version,
            'contentobject_id' => 1000 + $id,
            'language_code' => 'eng-GB',
            'data_type_string' => $type,
            'data_text' => '<section xmlns="http://docbook.org/ns/docbook">' . $text . '</section>',
        ]);
    }

    private function getFields()
    {
        return $this->connection->fetchAllAssociative('SELECT * FROM ibexa_content_field ORDER BY id, version');
    }

    private function runCheck()
    {
        return $this->runCommand(['--check' => true]);
    }

    private function runCommand(array $options)
    {
        $converter = $this->createMock(RichText::class);
        $converter->method('tagEmbeddedImages')->willReturnCallback(static function (DOMDocument $document) {
            $document->documentElement->appendChild($document->createElementNS('http://docbook.org/ns/docbook', 'tagged'));

            return 1;
        });
        $command = new ConvertXmlTextToRichTextCommand(
            $this->createMock(Repository::class),
            new ContentModelGateway($this->connection),
            $converter,
            sys_get_temp_dir(),
            new NullLogger()
        );
        $useErrors = libxml_use_internal_errors(true);
        try {
            $tester = new CommandTester($command);

            return [$tester->execute($options), $tester->getDisplay(true)];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($useErrors);
        }
    }
}
