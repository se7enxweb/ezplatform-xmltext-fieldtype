<?php

/**
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
namespace EzSystems\EzPlatformXmlTextFieldType\Tests\Command;

use Composer\Autoload\ClassLoader;
use Doctrine\DBAL\DriverManager;
use DOMDocument;
use eZ\Publish\Core\FieldType\XmlText\Converter\RichText;
use eZ\Publish\Core\FieldType\XmlText\Persistence\Legacy\ContentModelGateway;
use EzSystems\EzPlatformXmlTextFieldTypeBundle\Command\ConvertXmlTextToRichTextCommand;
use EzSystems\EzPlatformXmlTextFieldTypeBundle\Command\ConvertXmlTextToRichTextCommandSubProcess;
use eZ\Publish\API\Repository\Repository;
use Ibexa\FieldTypeRichText\RichText\Validator\Validator;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionClass;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * A field that would lose a part of its text stays as it is, and the command names it.
 */
class UnchangedFieldTest extends TestCase
{
    private $connection;

    private $directory;

    private $output;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/' . uniqid('xmltext_command_', true);
        mkdir($this->directory . '/bin', 0777, true);
        $this->connection = self::connect($this->directory);
        foreach ([
            'CREATE TABLE ezcontentclass (id INTEGER, identifier TEXT)',
            'CREATE TABLE ezcontentclass_attribute (id INTEGER, data_type_string TEXT, data_text2 TEXT)',
            'CREATE TABLE ezcontentobject_attribute (id INTEGER, version INTEGER, contentobject_id INTEGER,'
                . ' language_code TEXT, data_type_string TEXT, data_text TEXT)',
            "INSERT INTO ezcontentclass VALUES (5, 'image')",
            "INSERT INTO ezcontentclass_attribute VALUES (120, 'ezxmltext', '')",
        ] as $sql) {
            $this->connection->executeStatement($sql);
        }
        foreach ([1 => '<paragraph>text 1</paragraph>', 2 => '<paragraph>text 2</paragraph>', 3 => '<paragraph>text 3</paragraph>'] as $id => $text) {
            $this->addField($id, '<section>' . $text . '</section>');
        }
    }

    public function testFieldThatWouldLoseTextStaysAsItIs()
    {
        $before = $this->getFields();

        self::assertSame(1, $this->runCommand());

        $after = $this->getFields();
        self::assertSame($before[2], $after[2]);
        foreach ([1, 3] as $id) {
            self::assertSame('ezrichtext', $after[$id]['data_type_string']);
            self::assertStringContainsString('<para>text ' . $id . '</para>', $after[$id]['data_text']);
        }
        $this->assertFieldIsNamed(2, 'The converted text would lack 1 piece(s) of text.');
    }

    public function testDryRunNamesTheSameField()
    {
        $before = $this->getFields();

        self::assertSame(1, $this->runCommand(['--dry-run' => true]));

        self::assertSame($before, $this->getFields());
        $this->assertFieldIsNamed(2, 'The converted text would lack 1 piece(s) of text.');
    }

    public function testFieldThatCannotBeReadStaysAsItIs()
    {
        $this->connection->executeStatement('DELETE FROM ezcontentobject_attribute WHERE id = 2');
        $this->addField(4, '<section><paragraph>broken</section>');
        $before = $this->getFields();

        self::assertSame(1, $this->runCommand());

        self::assertSame($before[4], $this->getFields()[4], 'It does not get the text of another field');
        $this->assertFieldIsNamed(4, 'The XML cannot be read.');
    }

    /**
     * Two processes at a time. The unreadable field and the tag without a definition are in different ones.
     */
    public function testFieldsOfAllProcessesAreNamed()
    {
        $this->addField(4, '<section><paragraph>broken</section>');
        $this->addField(5, '<section><paragraph><custom name="tag"><paragraph>text 5</paragraph></custom></paragraph></section>');
        $before = $this->getFields();
        file_put_contents($this->directory . '/bin/console', sprintf(
            '<?php require %s; require %s; %s::runConsole(%s);',
            var_export(\dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2) . '/autoload.php', true),
            var_export(__FILE__, true),
            '\\' . self::class,
            var_export($this->directory, true)
        ));

        $workingDirectory = getcwd();
        chdir($this->directory);
        try {
            $dryRun = $this->runCommand(['--concurrency' => '2', '--dry-run' => true]);
            self::assertSame($before, $this->getFields());
            $this->assertFieldIsNamed(4, 'The XML cannot be read.');
            self::assertStringContainsString('- tag, in 1 field(s)', $this->output);
            $exitCode = $this->runCommand(['--concurrency' => '2']);
        } finally {
            chdir($workingDirectory);
        }

        self::assertSame([1, 1], [$dryRun, $exitCode], $this->output);
        $after = $this->getFields();
        self::assertSame($before[4], $after[4]);
        foreach ([1, 2, 3, 5] as $id) {
            self::assertSame('ezrichtext', $after[$id]['data_type_string'], 'Field ' . $id);
            self::assertStringContainsString('text ' . $id . '<', $after[$id]['data_text']);
        }
        $this->assertFieldIsNamed(4, 'The XML cannot be read.');
        self::assertStringContainsString('- tag, in 1 field(s)', $this->output);
    }

    /**
     * The console of the sub processes, with the real converter.
     */
    public static function runConsole($directory)
    {
        libxml_use_internal_errors(true);
        $schema = \dirname((new ReflectionClass(Validator::class))->getFileName(), 4)
            . '/bundle/Resources/richtext/schemas/docbook/ezpublish.rng';
        $command = new ConvertXmlTextToRichTextCommandSubProcess(
            (new self())->createMock(Repository::class),
            new ContentModelGateway(self::connect($directory)),
            new RichText(null, new NullLogger(), new Validator([$schema])),
            $directory,
            new NullLogger()
        );
        $command->setName('ezxmltext:convert-to-richtext-sub-process');
        $application = new Application();
        $application->add($command);
        $application->run();
    }

    private static function connect($directory)
    {
        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $directory . '/test.sqlite']);
    }

    public function testRunWithoutSuchFieldsSucceeds()
    {
        $this->connection->executeStatement('DELETE FROM ezcontentobject_attribute WHERE id = 2');

        self::assertSame(0, $this->runCommand());
        self::assertStringNotContainsString('unchanged', $this->output);
    }

    public function testValuesThatAreNotKeptAreNamed()
    {
        $this->connection->executeStatement('DELETE FROM ezcontentobject_attribute WHERE id = 2');
        foreach ([4, 5] as $id) {
            $this->addField($id, '<section xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><paragraph><custom name="quote" custom:class="k">text ' . $id . '</custom></paragraph></section>');
        }

        foreach ([['--dry-run' => true], []] as $options) {
            self::assertSame(0, $this->runCommand($options));
            self::assertStringContainsString('- quote, value "class", in 2 field(s)', $this->output);
        }
        self::assertSame('ezrichtext', $this->getFields()[5]['data_type_string']);
    }

    private function assertFieldIsNamed($id, $reason)
    {
        self::assertStringContainsString('1 field(s) were not converted and are unchanged:', $this->output);
        self::assertStringContainsString(
            sprintf('- Field #%d of content item #%d, version 1, language eng-GB: %s', $id, 1000 + $id, $reason),
            $this->output
        );
    }

    private function addField($id, $text)
    {
        $this->connection->insert('ezcontentobject_attribute', [
            'id' => $id,
            'version' => 1,
            'contentobject_id' => 1000 + $id,
            'language_code' => 'eng-GB',
            'data_type_string' => 'ezxmltext',
            'data_text' => $text,
        ]);
    }

    private function getFields()
    {
        $fields = [];
        foreach ($this->connection->fetchAllAssociative('SELECT * FROM ezcontentobject_attribute ORDER BY id') as $row) {
            $fields[(int)$row['id']] = $row;
        }

        return $fields;
    }

    private function runCommand(array $options = [])
    {
        // Loses the text of field 2 only
        $converter = $this->createMock(RichText::class);
        $converter->method('getErrors')->willReturn([]);
        $converter->method('getCustomTagLog')->willReturn([RichText::INLINE_CUSTOM_TAG => [], RichText::BLOCK_CUSTOM_TAG => []]);
        $converter->method('convert')->willReturnCallback(static function (DOMDocument $document) {
            return '<section xmlns="http://docbook.org/ns/docbook"><para>'
                . str_replace('text 2', 'text', $document->textContent) . '</para></section>';
        });
        $command = new ConvertXmlTextToRichTextCommand(
            $this->createMock(Repository::class),
            new ContentModelGateway($this->connection),
            $converter,
            $this->directory,
            new NullLogger()
        );

        $useErrors = libxml_use_internal_errors(true);
        try {
            $tester = new CommandTester($command);
            $exitCode = $tester->execute($options + ['--no-progress' => true]);
            $this->output = $tester->getDisplay(true);
        } catch (RuntimeException $e) {
            self::fail($e->getMessage() . "\n" . $tester->getDisplay(true));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($useErrors);
        }

        return $exitCode;
    }
}
