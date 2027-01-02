<?php

/**
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
namespace EzSystems\EzPlatformXmlTextFieldTypeBundle\Tests\Command;

use Doctrine\DBAL\DriverManager;
use eZ\Publish\Core\FieldType\XmlText\Converter\RichText;
use eZ\Publish\Core\FieldType\XmlText\Persistence\Legacy\ContentModelGateway;
use EzSystems\EzPlatformXmlTextFieldTypeBundle\Command\ConvertXmlTextToRichTextCommand;
use eZ\Publish\API\Repository\Repository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The option --check lists custom tags to look at and changes nothing.
 */
class CheckOptionTest extends TestCase
{
    const VALUES = '<ezconfig><ezvalue key="title">A title</ezvalue></ezconfig>';

    private $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement(
            'CREATE TABLE ezcontentobject_attribute (id INTEGER, version INTEGER, contentobject_id INTEGER,'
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

    private function addField($id, $version, $text, $type = 'ezrichtext')
    {
        $this->connection->insert('ezcontentobject_attribute', [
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
        return $this->connection->fetchAllAssociative('SELECT * FROM ezcontentobject_attribute ORDER BY id, version');
    }

    private function runCheck()
    {
        $command = new ConvertXmlTextToRichTextCommand(
            $this->createMock(Repository::class),
            new ContentModelGateway($this->connection),
            $this->createMock(RichText::class),
            sys_get_temp_dir(),
            new NullLogger()
        );
        $useErrors = libxml_use_internal_errors(true);
        try {
            $tester = new CommandTester($command);

            return [$tester->execute(['--check' => true]), $tester->getDisplay(true)];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($useErrors);
        }
    }
}
