<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
namespace EzSystems\EzPlatformXmlTextFieldType\Tests\FieldType\Converter;

use DOMDocument;
use eZ\Publish\Core\FieldType\XmlText\Converter\RichText;
use Ibexa\FieldTypeRichText\RichText\Validator\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * All text of a stored field is still there after it was converted to rich text.
 */
class CompleteTextTest extends TestCase
{
    #[DataProvider('getHtmlLiterals')]
    public function testHtmlLiteral(string $stored, string $expected): void
    {
        $document = $this->convert(
            '<paragraph xmlns:tmp="http://ez.no/namespaces/ezpublish3/temporary/">'
            . '<literal class="html">' . $stored . '</literal></paragraph>'
        );

        $content = $document->getElementsByTagName('ezcontent');
        self::assertSame(1, $content->length);
        self::assertSame('rawhtml', $content->item(0)->parentNode->getAttribute('name'));
        self::assertSame($expected, $content->item(0)->textContent);
        self::assertSame(0, $content->item(0)->getElementsByTagName('*')->length, 'The content is text only');
    }

    public static function getHtmlLiterals(): iterable
    {
        yield 'text' => ['a &lt;b&gt;c&lt;/b&gt; d', 'a <b>c</b> d'];
        yield 'text with "]]>"' => ['a ]]&gt; b', 'a ]]> b'];
        yield 'several sections' => ['<![CDATA[a ]]]]><![CDATA[> b]]>', 'a ]]> b'];
        yield 'element' => ['a <strong>b</strong> c', 'a b c'];
        yield 'element only' => ['<strong>a</strong>', 'a'];
        yield 'nested elements' => ['a <strong>b <emphasize>c</emphasize></strong> d', 'a b c d'];
        yield 'element with escaped text' => ['a <strong>&lt;i&gt;</strong> b', 'a <i> b'];
        yield 'comment' => ['a<!-- comment --> b', 'a b'];
        yield 'empty' => ['', ''];
    }

    /**
     * The text can be in several nodes that follow each other, also with a version of libxml that joins them when it
     * reads the field.
     */
    public function testHtmlLiteralInSeparateSections(): void
    {
        $stored = $this->load('<section><paragraph><literal class="html"/></paragraph></section>');
        $literal = $stored->getElementsByTagName('literal')->item(0);
        $literal->appendChild($stored->createCDATASection('a ]]'));
        $literal->appendChild($stored->createCDATASection('> b'));

        self::assertSame('a ]]> b', $this->convertDocument($stored)->getElementsByTagName('ezcontent')->item(0)->textContent);
    }

    #[DataProvider('getInlineCustomTags')]
    public function testInlineCustomTag(string $stored, string $expected): void
    {
        $document = $this->convert('<paragraph>x ' . $stored . ' y</paragraph>');

        self::assertSame(
            '<para>x ' . $expected . ' y</para>',
            $document->saveXML($document->getElementsByTagName('para')->item(0))
        );
    }

    public static function getInlineCustomTags(): iterable
    {
        yield 'text' => [
            '<custom name="tag">a</custom>',
            '<eztemplateinline name="tag"><ezcontent>a</ezcontent></eztemplateinline>',
        ];
        yield 'element' => [
            '<custom name="tag"><strong>a</strong></custom>',
            '<eztemplateinline name="tag"><ezcontent><emphasis role="strong">a</emphasis></ezcontent></eztemplateinline>',
        ];
        yield 'link' => [
            '<custom name="tag"><link url_id="1">a</link></custom>',
            '<eztemplateinline name="tag"><ezcontent><link xlink:href="ezurl://1" xlink:show="none">a</link></ezcontent></eztemplateinline>',
        ];
        yield 'element and settings' => [
            '<custom name="tag" custom:key="value"><strong>a</strong></custom>',
            '<eztemplateinline name="tag"><ezcontent><emphasis role="strong">a</emphasis></ezcontent>'
            . '<ezconfig><ezvalue key="key">value</ezvalue></ezconfig></eztemplateinline>',
        ];
        yield 'custom tag' => [
            '<custom name="tag"><custom name="inner">a</custom></custom>',
            '<eztemplateinline name="tag"><ezcontent><eztemplateinline name="inner"><ezcontent>a</ezcontent>'
            . '</eztemplateinline></ezcontent></eztemplateinline>',
        ];
        yield 'nothing' => ['<custom name="tag"/>', '<eztemplateinline name="tag"/>'];
        yield 'nothing but a comment' => ['<custom name="tag"><!-- comment --></custom>', '<eztemplateinline name="tag"/>'];
        yield 'nothing but settings' => [
            '<custom name="tag" custom:key="value"/>',
            '<eztemplateinline name="tag"><ezconfig><ezvalue key="key">value</ezvalue></ezconfig></eztemplateinline>',
        ];
    }

    private function convert(string $content): DOMDocument
    {
        return $this->convertDocument($this->load(
            '<section xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/">' . $content . '</section>'
        ));
    }

    /**
     * Converts a field as the command does, and checks the result against the schema of rich text.
     */
    private function convertDocument(DOMDocument $stored): DOMDocument
    {
        $schema = dirname((new ReflectionClass(Validator::class))->getFileName(), 4)
            . '/bundle/Resources/richtext/schemas/docbook/ezpublish.rng';
        $validator = new Validator([$schema]);

        $converted = $this->load((new RichText(null, null, $validator))->convert($stored));
        self::assertSame([], $validator->validateDocument($converted));

        return $converted;
    }

    private function load(string $xml): DOMDocument
    {
        $document = new DOMDocument();
        $document->preserveWhiteSpace = false;
        self::assertTrue($document->loadXML($xml));

        return $document;
    }
}
