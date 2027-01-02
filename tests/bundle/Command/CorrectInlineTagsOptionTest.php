<?php

/**
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
namespace EzSystems\EzPlatformXmlTextFieldTypeBundle\Tests\Command;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use eZ\Publish\Core\FieldType\XmlText\Converter\RichText;
use eZ\Publish\Core\FieldType\XmlText\Persistence\Legacy\ContentModelGateway;
use EzSystems\EzPlatformXmlTextFieldTypeBundle\Command\ConvertXmlTextToRichTextCommand;
use Ibexa\Contracts\Core\Repository\Repository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The option --correct-inline-tags changes only fields of rich text whose tags it can correct. Runs on the database in
 * DATABASE_URL, or on SQLite in memory.
 */
class CorrectInlineTagsOptionTest extends TestCase
{
    const TAG = '<eztemplateinline name="%s"><ezcontent><para>secret</para></ezcontent></eztemplateinline>';

    private $connection;

    protected function setUp(): void
    {
        $url = getenv('DATABASE_URL');
        $this->connection = DriverManager::getConnection(
            $url
                ? (new DsnParser(['mysql' => 'pdo_mysql', 'pgsql' => 'pdo_pgsql', 'sqlite' => 'pdo_sqlite']))->parse($url)
                : ['driver' => 'pdo_sqlite', 'memory' => true]
        );
        $this->connection->executeStatement(
            'CREATE TEMPORARY TABLE ibexa_content_field (id INTEGER, version INTEGER, contentobject_id INTEGER,'
            . ' language_code TEXT, data_type_string TEXT, data_text TEXT)'
        );
        $this->addField(1, 1, '<para>ä <emphasis>€</emphasis> ' . sprintf(self::TAG, 'box') . '</para>', 'ezrichtext');
        $this->addField(1, 2, '<para>' . sprintf(self::TAG, 'box') . '</para>');
        $this->addField(2, 1, '<para>' . sprintf(self::TAG, 'box') . '</para><para>' . sprintf(self::TAG, 'unknown') . '</para>');
        $this->addField(3, 1, '<para>nothing to correct</para>');
        $this->addField(4, 1, '<para>' . sprintf(self::TAG, 'box') . '</para>', 'ezxmltext');
        $this->addField(5, 1, '<para>broken');
    }

    public function testDryRunChangesNothing()
    {
        $before = $this->getFields();
        foreach ([['--dry-run' => true], ['--test-content-object' => 1001]] as $options) {
            list($exitCode, $output) = $this->runCommand($options);

            self::assertSame(isset($options['--dry-run']) ? 1 : 0, $exitCode, $output);
            self::assertStringContainsString((isset($options['--dry-run']) ? 3 : 2) . ' field(s) would be corrected. Nothing was changed:', $output);
            self::assertSame($before, $this->getFields());
        }
    }

    public function testFieldsAreCorrected()
    {
        $before = $this->getFields();
        list($exitCode, $output) = $this->runCommand([]);
        $after = $this->getFields();

        self::assertSame(1, $exitCode, 'A tag without a definition stays');
        self::assertStringContainsString('5 field(s) with rich text were read.', $output);
        self::assertStringContainsString('3 field(s) were corrected:', $output);
        self::assertStringContainsString('- Content item #1001, version 2, language eng-GB, field #1: box', $output);
        self::assertStringContainsString('2 field(s) were not corrected, or only in part:', $output);
        self::assertStringContainsString('- Content item #1002, version 1, language eng-GB, field #2: unknown (no definition)', $output);
        self::assertStringContainsString('- Content item #1005, version 1, language eng-GB, field #5: could not be read as XML', $output);
        self::assertStringNotContainsString('secret', $output);

        $block = '<eztemplate name="box"><ezcontent><para>secret</para></ezcontent></eztemplate>';
        self::assertStringContainsString('<para>ä <emphasis>€</emphasis> </para>' . $block . '</section>', $after[0]['data_text']);
        self::assertStringContainsString('">' . $block . '</section>', $after[1]['data_text']);
        self::assertStringContainsString($block . '<para>' . sprintf(self::TAG, 'unknown') . '</para>', $after[2]['data_text']);
        self::assertSame(\array_slice($before, 3), \array_slice($after, 3));
        self::assertSame(array_column($before, 'data_type_string'), array_column($after, 'data_type_string'));

        list(, $output) = $this->runCommand([]);
        self::assertStringContainsString('0 field(s) were corrected:', $output);
        self::assertSame($after, $this->getFields());
    }

    public function testUnreadableFieldAloneGivesAnError()
    {
        $this->connection->executeStatement('DELETE FROM ibexa_content_field WHERE id <> 5');
        list($exitCode, $output) = $this->runCommand(['--dry-run' => true]);

        self::assertSame(1, $exitCode, $output);
        self::assertStringContainsString('1 field(s) were not corrected, or only in part:', $output);
    }

    public function testFieldThatSomebodyChangesMeanwhileStays()
    {
        $converter = $this->createMock(RichText::class);
        $converter->method('correctInlineTags')->willReturnCallback(function () {
            $this->connection->executeStatement("UPDATE ibexa_content_field SET data_text = '<new/>' WHERE id = 1 AND version = 2");

            return [['box'], [], null];
        });
        $this->connection->executeStatement('DELETE FROM ibexa_content_field WHERE id <> 1 OR version <> 2');
        list($exitCode, $output) = $this->runCommand([], $converter);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('the field is unchanged, somebody changed it meanwhile: box', $output);
        self::assertSame('<new/>', $this->getFields()[0]['data_text']);
    }

    public function testFieldWithALossStays()
    {
        $converter = $this->createMock(RichText::class);
        $converter->method('correctInlineTags')->willReturn([['box'], [], 'the corrected text would not have the same content']);
        $before = $this->getFields();
        list($exitCode, $output) = $this->runCommand([], $converter);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('the field is unchanged, the corrected text would not have the same content: box', $output);
        self::assertSame($before, $this->getFields());
    }

    public function testOptionsThatDoNotFitAreRefused()
    {
        foreach ([['--check' => true], ['--fix-embedded-images-only' => true], ['--concurrency' => 2]] as $options) {
            try {
                $this->runCommand($options);
                self::fail('Not refused: ' . key($options));
            } catch (RuntimeException $e) {
                self::assertStringContainsString('--correct-inline-tags', $e->getMessage());
            }
        }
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

    private function runCommand(array $options, ?RichText $converter = null)
    {
        $command = new ConvertXmlTextToRichTextCommand(
            $this->createMock(Repository::class),
            new ContentModelGateway($this->connection),
            $converter ?? new RichText(null, null, null, ['box' => ['is_inline' => false]]),
            sys_get_temp_dir(),
            new NullLogger()
        );
        $useErrors = libxml_use_internal_errors(true);
        try {
            $tester = new CommandTester($command);

            return [$tester->execute($options + ['--correct-inline-tags' => true]), $tester->getDisplay(true)];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($useErrors);
        }
    }
}
