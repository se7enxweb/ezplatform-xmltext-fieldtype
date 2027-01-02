<?php

/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace EzSystems\EzPlatformXmlTextFieldTypeBundle\Tests\DependencyInjection;

use DOMDocument;
use eZ\Publish\Core\FieldType\XmlText\Converter;
use eZ\Publish\Core\FieldType\XmlText\Converter\Html5;
use eZ\Publish\Core\FieldType\XmlText\Converter\SimpleHtml;
use eZ\Publish\Core\MVC\ConfigResolverInterface;
use EzSystems\EzPlatformXmlTextFieldTypeBundle\DependencyInjection\EzSystemsEzPlatformXmlTextFieldTypeExtension;
use EzSystems\EzPlatformXmlTextFieldTypeBundle\Templating\Twig\Extension\XmlTextExtension;
use LogicException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;

/**
 * The settings name the stylesheets by their path. The path has to lead to the package that is installed, whatever
 * the name of its directory is. Run it in a project that has the package in its vendor directory.
 */
final class StylesheetsTest extends TestCase
{
    /** @var string */
    private $package;

    /** @var \Symfony\Component\DependencyInjection\ContainerBuilder */
    private $container;

    /** @var array */
    private $log = [];

    /** @var string */
    private $directory;

    protected function setUp(): void
    {
        $extension = new EzSystemsEzPlatformXmlTextFieldTypeExtension();
        $this->package = \dirname((new ReflectionClass($extension))->getFileName(), 3);

        $this->container = new ContainerBuilder();
        // no setting may depend on the place of the project
        $this->container->setParameter('kernel.project_dir', '/no/such/project');
        $this->container->setParameter('kernel.root_dir', '/no/such/project/app');
        (new YamlFileLoader($this->container, new FileLocator($this->package . '/bundle/Resources/config')))->load('default_settings.yml');
        $extension->load([], $this->container);

        $this->directory = sys_get_temp_dir() . '/stylesheets-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->directory . '/*'));
        rmdir($this->directory);
    }

    public function testThePackageIsTheInstalledOne(): void
    {
        self::assertStringContainsString('/vendor/', strtr($this->package, '\\', '/'));
    }

    public function testEveryStylesheetIsInThePackage(): void
    {
        $files = array_merge([$this->getMainStylesheet()], array_column($this->getStylesheets(), 'path'));

        self::assertCount(3, $files);
        foreach ($files as $file) {
            self::assertStringStartsWith($this->package . '/', $file);
            self::assertFileExists($file);
            self::assertTrue((new DOMDocument())->load($file), $file);
        }
    }

    public function testATextIsShownWithThem(): void
    {
        $main = $this->getMainStylesheet();
        $stylesheets = $this->getStylesheets();
        $resolver = $this->createMock(ConfigResolverInterface::class);
        $resolver->method('getParameter')->with('fieldtypes.ezxml.custom_xsl')->willReturn($stylesheets);
        $text = new DOMDocument();
        $text->loadXML(
            '<section xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><section><header>Title</header>'
            . '<paragraph>One <strong>bold</strong> word</paragraph></section></section>'
        );

        $html = (new Html5($main, $resolver, []))->convert($text);

        self::assertStringContainsString('<strong>bold</strong>', $html);
        self::assertMatchesPattern('~<h\d[^>]*>(<a[^>]*>\s*</a>)?\s*Title\s*</h\d>~', $html);
        self::assertStringNotContainsString('<paragraph', $html);
    }

    public function testADocumentWithoutContentShowsNothing(): void
    {
        $stylesheets = $this->getStylesheets();
        $main = $this->getMainStylesheet();
        $resolver = $this->createMock(ConfigResolverInterface::class);
        $resolver->method('getParameter')->with('fieldtypes.ezxml.custom_xsl')->willReturn($stylesheets);

        self::assertSame('', (new Html5($main, $resolver, []))->convert(new DOMDocument()));
    }

    public function testAMissingStylesheetOfThePackageStops(): void
    {
        $stylesheets = $this->getStylesheets();
        $stylesheets[] = ['path' => $this->package . '/lib/no-such-file.xsl', 'priority' => 0];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('/lib/no-such-file.xsl');
        $this->getConverter($stylesheets)->convert(self::getText());
    }

    public function testAMissingMainStylesheetStops(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('/no/such/main.xsl');
        $this->getConverter($this->getStylesheets(), '/no/such/main.xsl')->convert(self::getText());
    }

    /**
     * @dataProvider provideStylesheetsThatCannotBeUsed
     */
    public function testAStylesheetOfTheProjectThatCannotBeUsedIsLeftOut(?string $content): void
    {
        $path = $this->addFile('left-out.xsl', $content);
        $working = $this->addFile('working.xsl', self::getStylesheetWith('<xsl:template match="strong"><b><xsl:apply-templates/></b></xsl:template>'));
        $stylesheets = $this->getStylesheets();
        $stylesheets[] = ['path' => $path, 'priority' => 5];
        $stylesheets[] = ['path' => $working, 'priority' => 10];

        $html = $this->getConverter($stylesheets)->convert(self::getText());

        // the other ones are used, the added one still wins against that of the package
        self::assertStringContainsString('<b>bold</b>', $html);
        self::assertStringNotContainsString('<paragraph', $html);
        self::assertCount(1, $this->log);
        self::assertSame('error', $this->log[0][0]);
        self::assertSame(['path' => $path], $this->log[0][2]);
    }

    public static function provideStylesheetsThatCannotBeUsed(): iterable
    {
        yield 'missing' => [null];
        yield 'no XML' => ['<xsl:stylesheet'];
        yield 'no valid stylesheet' => [self::getStylesheetWith('<xsl:template match="strong[">x</xsl:template>')];
    }

    public function testATextThatCannotBeShownCompletelyIsShownInASimpleForm(): void
    {
        $converter = $this->getConverter($this->getStylesheetsThatFailAt('strong'));

        $html = $converter->convertField(self::getText(), ['content' => 12, 'version' => 3, 'field' => 45]);

        self::assertSame('<h2>Title</h2><p>One <strong>bold</strong> word &lt;i&gt;</p>', $html);
        self::assertCount(1, $this->log);
        self::assertSame('error', $this->log[0][0]);
        self::assertSame([12, 3, 45], [$this->log[0][2]['content'], $this->log[0][2]['version'], $this->log[0][2]['field']]);
        self::assertStringNotContainsString('bold', json_encode($this->log));
        self::assertStringNotContainsString('secret', json_encode($this->log));

        // the next text is shown with the stylesheets
        $other = new DOMDocument();
        $other->loadXML('<section><paragraph class="lead">Two</paragraph></section>');
        self::assertStringContainsString('<p class="lead">Two</p>', $converter->convert($other));
        self::assertCount(1, $this->log);
    }

    /**
     * Called by the stylesheet of getStylesheetsThatFailAt().
     */
    public static function failInStylesheet(): string
    {
        throw new LogicException('secret');
    }

    public function testTheSimpleFormWritesAFixedListOfElements(): void
    {
        $text = new DOMDocument();
        $text->loadXML(
            '<section xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/">'
            . '<header class="a">1 &amp; 2</header>'
            . '<paragraph class="b" align="left">a <link url="https://example.com/">link</link> <emphasize>e</emphasize></paragraph>'
            . '<paragraph ez-temporary="1"><ul class="c"><li>x</li></ul><ol><li>y</li></ol></paragraph>'
            . '<table border="1"><tr><th>h</th><td width="5">d</td></tr></table>'
            . '<paragraph><line>1</line><line>2</line><custom name="quote" custom:author="A">q</custom><other>o</other></paragraph>'
            . '<paragraph>[<embed object_id="1"><![CDATA[<div>embedded</div>]]></embed><embed-inline object_id="1">embedded</embed-inline>'
            . '<literal class="html">&lt;b&gt;html&lt;/b&gt;</literal><literal>&lt;code&gt;</literal>]</paragraph>'
            . '</section>'
        );

        self::assertSame(
            '<h1>1 &amp; 2</h1><p>a link <em>e</em></p><ul><li>x</li></ul><ol><li>y</li></ol>'
            . '<table><tr><th>h</th><td>d</td></tr></table><p>1<br>2qo</p><p>[&lt;code&gt;]</p>',
            (new SimpleHtml())->convert($text)
        );
    }

    public function testTheFilterHandsOverThePlace(): void
    {
        $extension = new XmlTextExtension($this->getConverter($this->getStylesheetsThatFailAt('strong')));

        $extension->xmltextToHtml5(self::getText());
        $extension->xmltextToHtml5(self::getText(), ['content' => 7]);

        self::assertCount(2, $this->log);
        self::assertArrayNotHasKey('content', $this->log[0][2]);
        self::assertSame(7, $this->log[1][2]['content']);
    }

    public function testTheFilterWorksWithAConverterOfTheProject(): void
    {
        $converter = $this->createMock(Converter::class);
        $converter->expects(self::exactly(2))->method('convert')->willReturn('<p>own</p>');
        $extension = new XmlTextExtension($converter);

        self::assertSame('<p>own</p>', $extension->xmltextToHtml5(self::getText()));
        self::assertSame('<p>own</p>', $extension->xmltextToHtml5(self::getText(), ['content' => 7]));
    }

    public function testAnErrorIsLoggedAlthoughTheTextIsShown(): void
    {
        $path = $this->addFile('reports.xsl', self::getStylesheetWith(
            '<xsl:template match="strong"><b><xsl:value-of select="document(\'/no/such/file.xml\')"/><xsl:apply-templates/></b></xsl:template>'
        ));
        $converter = $this->getConverter(array_merge($this->getStylesheets(), [['path' => $path, 'priority' => 10]]));

        $html = $converter->convertField(self::getText(), ['content' => 12, 'version' => 3, 'field' => 45]);

        self::assertStringContainsString('<b>bold</b>', $html);
        self::assertCount(1, $this->log);
        self::assertSame('warning', $this->log[0][0]);
        self::assertSame([12, 3, 45], [$this->log[0][2]['content'], $this->log[0][2]['version'], $this->log[0][2]['field']]);
        self::assertStringStartsWith('XSLT error ', $this->log[0][2]['reason']);
        self::assertStringNotContainsString('bold', json_encode($this->log));
    }

    private static function getText(): DOMDocument
    {
        $text = new DOMDocument();
        $text->loadXML('<section><section><header>Title</header><paragraph>One <strong>bold</strong> word &lt;i&gt;</paragraph></section></section>');

        return $text;
    }

    private static function getStylesheetWith(string $templates): string
    {
        return '<xsl:stylesheet version="1.0" xmlns:xsl="http://www.w3.org/1999/XSL/Transform" xmlns:php="http://php.net/xsl"'
            . ' exclude-result-prefixes="php">' . $templates . '</xsl:stylesheet>';
    }

    private function getStylesheetsThatFailAt(string $element): array
    {
        $path = $this->addFile('fails.xsl', self::getStylesheetWith(
            '<xsl:template match="' . $element . '"><xsl:value-of select="php:function(\'' . self::class . '::failInStylesheet\')"/></xsl:template>'
        ));

        return array_merge($this->getStylesheets(), [['path' => $path, 'priority' => 10]]);
    }

    private function addFile(string $name, ?string $content): string
    {
        $path = $this->directory . '/' . $name;
        if ($content !== null) {
            file_put_contents($path, $content);
        }

        return $path;
    }

    private function getConverter(array $stylesheets, ?string $main = null): Html5
    {
        $resolver = $this->createMock(ConfigResolverInterface::class);
        $resolver->method('getParameter')->with('fieldtypes.ezxml.custom_xsl')->willReturn($stylesheets);
        $converter = new Html5($main ?? $this->getMainStylesheet(), $resolver);
        $logger = $this->createMock(LoggerInterface::class);
        foreach (['error', 'warning'] as $level) {
            $logger->method($level)->willReturnCallback(function ($message, array $context = []) use ($level) {
                $this->log[] = [$level, $message, $context];
            });
        }
        $converter->setLogger($logger);

        return $converter;
    }

    private static function assertMatchesPattern(string $pattern, string $text): void
    {
        self::assertSame(1, preg_match($pattern, $text), $text);
    }

    private function getMainStylesheet(): string
    {
        return $this->container->getParameterBag()->resolveValue('%ezpublish.fieldType.ezxmltext.converter.html5.resources%');
    }

    private function getStylesheets(): array
    {
        return $this->container->getParameterBag()->resolveValue('%ezsettings.default.fieldtypes.ezxml.custom_xsl%');
    }
}
