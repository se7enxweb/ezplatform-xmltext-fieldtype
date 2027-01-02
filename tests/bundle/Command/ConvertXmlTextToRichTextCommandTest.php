<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace EzSystems\EzPlatformXmlTextFieldTypeBundle\Tests\Command;

use Closure;
use Composer\Autoload\ClassLoader;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use DOMDocument;
use Error;
use eZ\Publish\API\Repository\PermissionResolver;
use eZ\Publish\API\Repository\Repository;
use eZ\Publish\API\Repository\UserService;
use eZ\Publish\API\Repository\Values\User\User;
use eZ\Publish\Core\FieldType\XmlText\Converter\RichText;
use eZ\Publish\Core\FieldType\XmlText\Persistence\Legacy\ContentModelGateway;
use EzSystems\EzPlatformXmlTextFieldTypeBundle\Command\ConvertXmlTextToRichTextCommand;
use EzSystems\EzPlatformXmlTextFieldTypeBundle\Command\ConvertXmlTextToRichTextCommandSubProcess;
use EzSystems\EzPlatformRichText\eZ\RichText\Validator\Validator;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use ReflectionClass;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Container;
use TypeError;

/**
 * Runs the whole command on the database in DATABASE_URL, or on SQLite in memory.
 */
final class ConvertXmlTextToRichTextCommandTest extends TestCase
{
    private const STORED = '<?xml version="1.0" encoding="utf-8"?>'
        . '<section xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><paragraph>%s</paragraph></section>';

    private const UNREADABLE = '<section><paragraph>secret <strong>text</paragraph></section>';

    private Connection $connection;

    private string $directory;

    private string $output = '';

    /** @var string[] */
    private array $errors = [];

    /** @var string[] */
    private array $notes = [];

    private ?string $stopAfter = null;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/' . uniqid('xmltext_command_', true);
        mkdir($this->directory);
        $this->connection = DriverManager::getConnection(['url' => getenv('DATABASE_URL') ?: 'sqlite:///:memory:']);
        $this->createTables('CREATE TEMPORARY TABLE');
    }

    private function createTables(string $create): void
    {
        foreach ([
            $create . ' ezcontentclass (id INTEGER, status INTEGER, identifier TEXT)',
            $create . ' ezcontentclass_attribute'
                . ' (id INTEGER, status INTEGER, identifier TEXT, data_type_string TEXT, data_text2 TEXT)',
            $create . ' ezcontentobject_attribute (id INTEGER, version INTEGER, contentobject_id INTEGER,'
                . ' contentclassattribute_id INTEGER, language_code TEXT, data_type_string TEXT, data_text TEXT)',
            "INSERT INTO ezcontentclass VALUES (5, 0, 'image')",
            "INSERT INTO ezcontentclass_attribute VALUES (120, 0, 'body', 'ezxmltext', '')",
        ] as $sql) {
            $this->connection->exec($sql);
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
            ['ezrichtext'],
            array_column($this->connection->fetchAll('SELECT data_type_string FROM ezcontentclass_attribute'), 'data_type_string')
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

    public function testInlineTagWithParagraphsIsNamed(): void
    {
        $this->addField(1, 1, 'a <custom name="word">b</custom>');
        $this->addField(2, 1, '<custom name="tag"><paragraph>c</paragraph></custom>');
        $this->addField(3, 1, '<custom name="tag"><paragraph>d</paragraph></custom>');

        self::assertSame(0, $this->runCommand(['--dry-run' => true]));
        self::assertStringContainsString('- tag, in 2 field(s)', $this->output);

        self::assertSame(0, $this->runCommand());
        self::assertStringContainsString('- tag, in 2 field(s)', $this->output);
        self::assertStringNotContainsString('- word', $this->output);
    }

    public function testValuesThatAreNotKeptAreNamed(): void
    {
        $this->addField(1, 1, '<custom name="sub" custom:class="k">a</custom>');
        $this->addField(2, 1, '<custom name="sub" custom:class="k">b</custom> <custom name="sub" custom:unit="m">c</custom>');

        foreach ([['--dry-run' => true], []] as $options) {
            self::assertSame(0, $this->runCommand($options));
            self::assertStringContainsString('- sub, value "class", in 2 field(s)', $this->output);
            self::assertStringNotContainsString('"unit"', $this->output);
        }
        self::assertSame([], $this->getFields('ezxmltext'));
    }

    public function testDryRunNamesAFieldThatWouldLoseText(): void
    {
        $this->addField(2, 1, 'text 2');
        $before = $this->getFields('ezxmltext');
        $converter = $this->createStub(RichText::class);
        $converter->method('getErrors')->willReturn([]);
        $converter->method('getCustomTagLog')->willReturn(['inline' => [], 'block' => []]);
        $converter->method('convert')->willReturn('<section xmlns="http://docbook.org/ns/docbook"><para>text</para></section>');

        self::assertSame(1, $this->runCommand(['--dry-run' => true], 1000, $converter));

        self::assertSame($before, $this->getFields('ezxmltext'));
        self::assertStringContainsString(
            '- Field "body" (#2) of content item #1002, version 1, language eng-GB: The converted text would lack 1 piece(s) of text.',
            $this->output
        );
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
     *
     * @dataProvider getPlacesOfUnreadableFields
     */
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
                self::assertSame('ezrichtext', $this->getRow($id, 1)['data_type_string']);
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
        yield 'a part of the text' => ['<section xmlns="http://docbook.org/ns/docbook"><para>text</para></section>'];
    }

    /**
     * @dataProvider getUnusableResults
     */
    public function testFieldWithoutACompleteResultStaysAsItIs($result): void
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

    public function testFaultInTheConverterDoesNotStopTheOtherFields(): void
    {
        foreach ([1, 2, 3] as $id) {
            $this->addField($id, 1, 'text ' . $id);
        }
        $before = $this->getRow(2, 1);
        $real = self::createConverter($this->createLogger());
        $converter = $this->createStub(RichText::class);
        $converter->method('getErrors')->willReturn([]);
        $converter->method('getCustomTagLog')->willReturn(['inline' => [], 'block' => []]);
        $converter->method('convert')->willReturnCallback(
            static function (DOMDocument $document) use ($real) {
                if ($document->textContent === 'text 2') {
                    throw new TypeError('wrong type');
                }

                return $real->convert($document);
            }
        );

        self::assertSame(1, $this->runCommand([], 1000, $converter));

        self::assertSame($before, $this->getRow(2, 1));
        self::assertSame(['text 1', 'text 3'], array_map([$this, 'getText'], $this->getFields()));
        self::assertStringContainsString(
            '- Field "body" (#2) of content item #1002, version 1, language eng-GB: TypeError: wrong type',
            $this->output
        );
    }

    /**
     * Two sub-processes at a time and four parts. The unreadable field is alone in the last part.
     */
    public function testSubProcessesConvertAllFields(): void
    {
        $this->connection = self::connectToFile($this->directory);
        $this->createTables('CREATE TABLE');
        foreach (range(1, 7) as $id) {
            $this->addField($id, 1, 'text ' . $id, $id === 7 ? self::UNREADABLE : null);
        }
        $before = $this->getRow(7, 1);
        mkdir($this->directory . '/bin');
        file_put_contents($this->directory . '/bin/console', sprintf(
            '<?php require %s; require %s; %s::runConsole(%s);',
            var_export(dirname((string)(new ReflectionClass(ClassLoader::class))->getFileName(), 2) . '/autoload.php', true),
            var_export(__FILE__, true),
            '\\' . self::class,
            var_export($this->directory, true)
        ));

        $workingDirectory = (string)getcwd();
        chdir($this->directory);
        try {
            $exitCode = $this->runCommand(['--concurrency' => '2'], 2);
        } finally {
            chdir($workingDirectory);
        }

        self::assertSame(1, $exitCode, $this->output);
        self::assertSame($before, $this->getRow(7, 1));
        self::assertSame(
            ['text 1', 'text 2', 'text 3', 'text 4', 'text 5', 'text 6'],
            array_map([$this, 'getText'], $this->getFields())
        );
        self::assertStringContainsString('1 field(s) could not be converted', $this->output);
        self::assertStringContainsString('- Field "body" (#7) of content item #1007, version 1, language eng-GB: ', $this->output);

        self::assertSame([], preg_grep('/^Converted ezxmltext field /', $this->notes), 'Only sub-processes convert');
        $converted = [];
        foreach ((array)file($this->directory . '/sub-processes.log', FILE_IGNORE_NEW_LINES) as $line) {
            if (preg_match('/^(\d+) Converted ezxmltext field #(\d+) /', (string)$line, $match) === 1) {
                $converted[$match[1]][] = (int)$match[2];
            }
        }
        sort($converted);
        self::assertSame([[1, 2], [3, 4], [5, 6]], $converted, 'Each part in a process of its own, each field once');
    }

    /**
     * The console of the sub-processes.
     */
    public static function runConsole(string $directory): void
    {
        libxml_use_internal_errors(true);
        $logger = new class($directory . '/sub-processes.log') extends AbstractLogger {
            private $file;

            public function __construct(string $file)
            {
                $this->file = $file;
            }

            public function log($level, $message, array $context = []): void
            {
                file_put_contents($this->file, getmypid() . ' ' . $message . "\n", FILE_APPEND | LOCK_EX);
            }
        };
        $command = new ConvertXmlTextToRichTextCommandSubProcess(
            new ContentModelGateway(self::connectToFile($directory)),
            self::createConverter($logger),
            $directory,
            $logger
        );
        $command->setContainer((new self())->createContainer());
        $application = new Application();
        $application->addCommands([$command]);
        $application->run();
    }

    private static function connectToFile(string $directory): Connection
    {
        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $directory . '/test.sqlite']);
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
        $this->connection->update('ezcontentobject_attribute', ['data_text' => sprintf(self::STORED, 'b')], ['id' => 2]);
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
        $this->stopAfter = 'Converted ezxmltext field #3 to richtext';
        try {
            $this->runCommand([], 2);
            self::fail('The run was not stopped');
        } catch (Error $e) {
            self::assertSame('stopped', $e->getMessage());
        }
        $this->stopAfter = null;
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
     *
     * @dataProvider getBatchSizes
     */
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

    /**
     * @dataProvider getBatchSizes
     */
    public function testEmbeddedImagesOfAllFieldsAreCorrected(int $batchSize): void
    {
        $this->addVersions();
        $this->connection->exec("UPDATE ezcontentobject_attribute SET data_type_string = 'ezrichtext'");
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
        $this->connection->insert('ezcontentobject_attribute', [
            'id' => $id,
            'version' => $version,
            'contentobject_id' => 1000 + $id,
            'contentclassattribute_id' => 120,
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
        return (array)$this->connection->fetchAssoc(
            'SELECT * FROM ezcontentobject_attribute WHERE id = ? AND version = ?',
            [$id, $version]
        );
    }

    private function createContainer(): Container
    {
        $repository = $this->createRepository();
        $container = new Container();
        $container->set('ezpublish.api.repository', $repository);
        $container->set('ezpublish.api.service.user', $repository->getUserService());

        return $container;
    }

    private function createRepository(): Repository
    {
        $userService = $this->createStub(UserService::class);
        $userService->method('loadUserByLogin')->willReturn($this->createStub(User::class));
        $repository = $this->createStub(Repository::class);
        $repository->method('getUserService')->willReturn($userService);
        $repository->method('getPermissionResolver')->willReturn($this->createStub(PermissionResolver::class));

        return $repository;
    }

    private static function createConverter(LoggerInterface $logger): RichText
    {
        $schema = dirname((string)(new ReflectionClass(Validator::class))->getFileName(), 2)
            . '/Resources/schemas/docbook/ezpublish.rng';

        return new RichText(null, $logger, new Validator([$schema]));
    }

    private function createLogger(): AbstractLogger
    {
        return new class($this->errors, $this->notes, $this->stopAfter) extends AbstractLogger {
            private $errors;

            private $notes;

            private $stopAfter;

            /**
             * @param string[] $errors
             * @param string[] $notes
             */
            public function __construct(array &$errors, array &$notes, ?string $stopAfter)
            {
                $this->errors = &$errors;
                $this->notes = &$notes;
                $this->stopAfter = $stopAfter;
            }

            public function log($level, $message, array $context = []): void
            {
                if ($level === LogLevel::ERROR) {
                    $this->errors[] = (string)$message;
                } else {
                    $this->notes[] = (string)$message;
                }
                if ((string)$message === $this->stopAfter) {
                    throw new Error('stopped');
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
        RichText $converter = null,
        string $class = ConvertXmlTextToRichTextCommand::class
    ): int {
        $arguments = [
            new ContentModelGateway($this->connection),
            $converter ?? self::createConverter($this->createLogger()),
            $this->directory,
            $this->createLogger(),
        ];
        $command = new $class(...$arguments);
        $command->setContainer($this->createContainer());
        $setBatchSize = function (int $batchSize): void {
            $this->batchSize = $batchSize;
        };
        Closure::bind($setBatchSize, $command, ConvertXmlTextToRichTextCommand::class)($batchSize);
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
    private function getFields(string $type = 'ezrichtext'): array
    {
        return array_column($this->connection->fetchAll('SELECT data_text FROM ezcontentobject_attribute WHERE data_type_string = ? ORDER BY id, version', [$type]), 'data_text');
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
