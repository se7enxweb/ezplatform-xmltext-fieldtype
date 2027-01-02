<?php

/**
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
namespace EzSystems\EzPlatformXmlTextFieldType\Tests\FieldType\Converter;

use DOMDocument;
use eZ\Publish\Core\FieldType\XmlText\Converter\MissingContent;
use eZ\Publish\Core\FieldType\XmlText\Converter\RichText;
use Ibexa\FieldTypeRichText\RichText\Validator\Validator;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The definition of a custom tag decides whether it becomes a block or an inline tag, and no part of a text is lost.
 */
class CustomTagDefinitionTest extends TestCase
{
    const TAG = '<custom name="box" custom:title="A title"><paragraph>Inside</paragraph></custom>';
    const MARKER = ' xmlns:tmp="http://ez.no/namespaces/ezpublish3/temporary/"';
    const BOX = '<eztemplate name="box"><ezcontent><para>Inside</para></ezcontent><ezconfig><ezvalue key="title">A title</ezvalue></ezconfig></eztemplate>';

    public function testTagsOfStoredTexts()
    {
        foreach ($this->getTexts() as $name => list($stored, $expected)) {
            $document = $this->load($stored);
            $converted = $this->convert($document);

            self::assertSame($expected, $this->getContent($converted), $name);
            self::assertSame([], (new MissingContent())->find($this->load($stored), $converted), $name);
        }
    }

    private function getTexts()
    {
        $empty = '<eztemplate name="line"><ezcontent/><ezconfig><ezvalue key="style">dashed</ezvalue></ezconfig></eztemplate>';

        return [
            'with the marker of Exponential' => ['<paragraph' . self::MARKER . '>' . self::TAG . '</paragraph>', self::BOX],
            'without the marker' => ['<paragraph>' . self::TAG . '</paragraph>', self::BOX],
            'between two texts' => ['<paragraph>Before' . self::TAG . 'after</paragraph>', '<para>Before</para>' . self::BOX . '<para>after</para>'],
            'between two lines' => [
                '<paragraph><line>Before</line>' . self::TAG . '<line>after</line></paragraph>',
                '<para><literallayout class="normal">Before</literallayout></para>' . self::BOX . '<para><literallayout class="normal">after</literallayout></para>',
            ],
            'two tags' => ['<paragraph>' . self::TAG . self::TAG . '</paragraph>', self::BOX . self::BOX],
            'alone in a line' => ['<paragraph><line>' . self::TAG . '</line></paragraph>', self::BOX],
            'alone in a line, with a second line' => [
                '<paragraph><line>' . self::TAG . '</line><line>after</line></paragraph>',
                self::BOX . '<para><literallayout class="normal">after</literallayout></para>',
            ],
            'in formatted text' => [
                '<paragraph>a <strong>b' . self::TAG . 'c</strong></paragraph>',
                '<para>a <emphasis role="strong">b</emphasis></para>' . self::BOX . '<para><emphasis role="strong">c</emphasis></para>',
            ],
            'without content' => ['<paragraph><custom name="line" custom:style="dashed"/></paragraph>', $empty],
            'in a list item' => [
                '<paragraph' . self::MARKER . '><ul><li><paragraph>' . self::TAG . '</paragraph></li></ul></paragraph>',
                '<itemizedlist><listitem>' . self::BOX . '</listitem></itemizedlist>',
            ],
            'inline' => [
                '<paragraph>a <custom name="word" custom:title="T">b</custom> c</paragraph>',
                '<para>a <eztemplateinline name="word"><ezcontent>b</ezcontent><ezconfig><ezvalue key="title">T</ezvalue></ezconfig></eztemplateinline> c</para>',
            ],
            'inline alone, with the marker' => [
                '<paragraph' . self::MARKER . '><custom name="word">b</custom></paragraph>',
                '<para><eztemplateinline name="word"><ezcontent>b</ezcontent></eztemplateinline></para>',
            ],
            // Without a definition the marker decides, as before
            'unknown, with the marker' => [
                '<paragraph' . self::MARKER . '><custom name="unknown"><paragraph>Inside</paragraph></custom></paragraph>',
                '<eztemplate name="unknown"><ezcontent><para>Inside</para></ezcontent></eztemplate>',
            ],
            'unknown, inline' => [
                '<paragraph>a <custom name="unknown">b</custom> c</paragraph>',
                '<para>a <eztemplateinline name="unknown"><ezcontent>b</ezcontent></eztemplateinline> c</para>',
            ],
        ];
    }

    /**
     * The editor loses the values of an inline tag with paragraphs in it.
     */
    public function testInlineTagsWithParagraphsAreNamed()
    {
        $unknown = '<custom name="unknown"><paragraph>Inside</paragraph></custom>';
        $texts = [
            '<paragraph>' . $unknown . '</paragraph>' => ['unknown'],
            '<paragraph><strong>' . $unknown . '</strong></paragraph>' => ['unknown'],
            '<paragraph>a <custom name="word">' . self::TAG . '</custom></paragraph>' => ['box'],
            '<paragraph>a <custom name="word">b</custom></paragraph>' => [],
            '<paragraph>' . self::TAG . '</paragraph>' => [],
        ];
        foreach ($texts as $stored => $expected) {
            $converted = $this->convert($this->load($stored));
            self::assertSame($expected, (new MissingContent())->findInlineTagsWithBlocks($converted), $stored);
            self::assertSame([], (new MissingContent())->find($this->load($stored), $converted), $stored);
        }
    }

    /**
     * Quotes and text formats are no templates: their own values become attributes, a class and an alignment do not.
     */
    public function testValuesOfQuotesAndFormatsThatAreNotKeptAreNamed()
    {
        $texts = [
            '<paragraph>a <custom name="sub" custom:unit="m">b</custom></paragraph>' => [],
            '<paragraph>a <custom name="underline" custom:unit="m">b</custom></paragraph>' => [],
            '<paragraph>a <custom name="underline" custom:class="k">b</custom></paragraph>' => ['underline, value "class"'],
            '<paragraph' . self::MARKER . '><custom name="quote" custom:author="A"><paragraph>b</paragraph></custom></paragraph>' => [],
            '<paragraph' . self::MARKER . '><custom name="quote" custom:author="A" custom:class="k" custom:align="right"><paragraph>b</paragraph></custom></paragraph>' => ['quote, value "class"', 'quote, value "align"'],
            '<paragraph>a <custom name="word" custom:title="T">b</custom></paragraph>' => [],
        ];
        foreach ($texts as $stored => $expected) {
            $converted = $this->convert($this->load($stored));
            self::assertSame($expected, (new MissingContent())->findValuesNotKept($this->load($stored), $converted), $stored);
            self::assertSame([], (new MissingContent())->find($this->load($stored), $converted), $stored);
        }
        self::assertSame(
            ['quote, value "author"'],
            (new MissingContent())->findValuesNotKept(
                $this->load('<paragraph><custom name="quote" custom:author="A">b</custom></paragraph>'),
                $this->loadRichText('<blockquote><para>b</para></blockquote>')
            )
        );
    }

    public function testMissingContentIsNamedWithoutTheText()
    {
        $stored = $this->load('<paragraph>One <strong>two</strong> one</paragraph><paragraph>' . self::TAG . '</paragraph>');
        $check = new MissingContent();

        self::assertSame(
            ['2 piece(s) of text', 'the value "title" of the custom tag "box"'],
            $check->find($stored, $this->loadRichText('<para>One one</para><eztemplate name="box"/>'))
        );
        self::assertSame(
            ['the value "title" of the custom tag "box"'],
            $check->find($stored, $this->loadRichText(
                '<para>One two one</para><eztemplate name="box"><ezcontent><para>Inside</para></ezcontent><ezconfig><ezvalue key="title">Other</ezvalue></ezconfig></eztemplate>'
            ))
        );
        self::assertSame([], $check->find($stored, $this->loadRichText('<para>One two one</para>' . self::BOX)));
    }

    private function convert(DOMDocument $document)
    {
        $root = \dirname((new ReflectionClass(Validator::class))->getFileName(), 4);
        $validator = new Validator([$root . '/bundle/Resources/richtext/schemas/docbook/ezpublish.rng']);
        $definitions = ['box' => ['is_inline' => false], 'line' => ['is_inline' => false], 'word' => ['is_inline' => true]];

        $converted = new DOMDocument();
        self::assertTrue($converted->loadXML((new RichText(null, null, $validator, $definitions))->convert($document)));

        return $converted;
    }

    private function getContent(DOMDocument $document)
    {
        $content = preg_replace('/^.*?<section[^>]*>|<\/section>\s*$/s', '', $document->saveXML());

        return trim(preg_replace(['/>\s+</', '/\n\s*</'], ['><', '<'], $content));
    }

    private function load($content)
    {
        $document = new DOMDocument();
        self::assertTrue($document->loadXML('<section xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/">' . $content . '</section>'));

        return $document;
    }

    private function loadRichText($content)
    {
        $document = new DOMDocument();
        self::assertTrue($document->loadXML('<section xmlns="http://docbook.org/ns/docbook">' . $content . '</section>'));

        return $document;
    }
}
