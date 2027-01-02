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
 * Inline tags with paragraphs become what their definition says, and no part of the text is lost.
 */
class InlineTagCorrectionTest extends TestCase
{
    const VALUES = '<ezconfig><ezvalue key="title">A title</ezvalue></ezconfig>';
    const INLINE = '<eztemplateinline name="box"><ezcontent><para>Inside</para></ezcontent>' . self::VALUES . '</eztemplateinline>';
    const BOX = '<eztemplate name="box"><ezcontent><para>Inside</para></ezcontent>' . self::VALUES . '</eztemplate>';

    public function testTagsAreCorrected()
    {
        $word = '<eztemplateinline name="word"><ezcontent>%s</ezcontent>' . self::VALUES . '</eztemplateinline>';
        $texts = [
            '<para>' . self::INLINE . '</para>' => self::BOX,
            '<para>one <emphasis>two</emphasis> ' . self::INLINE . ' three</para>' => '<para>one <emphasis>two</emphasis> </para>' . self::BOX . '<para> three</para>',
            '<para>a <emphasis role="strong">b' . self::INLINE . 'c</emphasis> d</para>' => '<para>a <emphasis role="strong">b</emphasis></para>' . self::BOX . '<para><emphasis role="strong">c</emphasis> d</para>',
            '<para>' . self::INLINE . ' ' . self::INLINE . '</para>' => self::BOX . self::BOX,
            '<para xml:id="place">one' . self::INLINE . 'two</para>' => '<para xml:id="place">one</para>' . self::BOX . '<para>two</para>',
            '<para xml:id="place">' . self::INLINE . 'two</para>' => self::BOX . '<para xml:id="place">two</para>',
            '<itemizedlist><listitem><para>one' . self::INLINE . '</para></listitem></itemizedlist>' => '<itemizedlist><listitem><para>one</para>' . self::BOX . '</listitem></itemizedlist>',
            '<para>a ' . sprintf($word, '<para>b <emphasis>c</emphasis></para>') . ' d</para>' => '<para>a ' . sprintf($word, 'b <emphasis>c</emphasis>') . ' d</para>',
        ];
        foreach ($texts as $stored => $expected) {
            $before = $this->load($stored);
            list($corrected, $left, $reason, $after) = $this->correct($stored);

            self::assertNotSame([], $corrected, $stored);
            self::assertSame([], $left, $stored);
            self::assertNull($reason, $stored);
            self::assertSame($this->getContent($this->load($expected)), $this->getContent($after), $stored);
            self::assertTrue((new MissingContent())->isSameContent($before, $after), $stored);
            // A second run finds nothing more
            self::assertSame([[], [], null], (new RichText(null, null, $this->getValidator(), $this->getDefinitions()))->correctInlineTags($after), $stored);
        }
    }

    public function testTagInsideOfATagIsCorrected()
    {
        $inner = '<eztemplateinline name="box"><ezcontent><para>Inner</para></ezcontent></eztemplateinline>';
        $outer = '<para><eztemplateinline name="box"><ezcontent><para>a' . $inner . 'b</para></ezcontent></eztemplateinline></para>';
        list($corrected, $left, $reason, $after) = $this->correct($outer);

        self::assertSame([['box', 'box'], [], null], [$corrected, $left, $reason]);
        self::assertSame(
            '<eztemplate name="box"><ezcontent><para>a</para><eztemplate name="box"><ezcontent><para>Inner</para></ezcontent></eztemplate><para>b</para></ezcontent></eztemplate>',
            $this->getContent($after)
        );
    }

    public function testTagsThatStayAreNamed()
    {
        $texts = [
            '<para><link xlink:href="ezurl://1">a' . self::INLINE . '</link></para>' => 'box (inside of "link")',
            '<title>a' . self::INLINE . '</title>' => 'box (inside of "title")',
            '<para xml:id="place">' . self::INLINE . '</para>' => 'box (alone in a paragraph or a format with an id)',
            '<para>' . str_replace('"box"', '"unknown"', self::INLINE) . '</para>' => 'unknown (no definition)',
            '<para><eztemplateinline name="word"><ezcontent><para>a</para><para>b</para></ezcontent></eztemplateinline></para>' => 'word (defined as an inline tag, but it has more than one plain paragraph)',
            '<para><eztemplateinline name="word"><ezcontent><para>a<itemizedlist><listitem><para>b</para></listitem></itemizedlist></para></ezcontent></eztemplateinline></para>' => 'word (defined as an inline tag, but it has more than one plain paragraph)',
        ];
        foreach ($texts as $stored => $expected) {
            list($corrected, $left, $reason, $after) = $this->correct($stored);

            self::assertSame([[], [$expected], null], [$corrected, $left, $reason], $stored);
            self::assertSame($this->getContent($this->load($stored)), $this->getContent($after), $stored);
        }
    }

    public function testRightTagsAreNotTouched()
    {
        foreach ([self::BOX, '<para>a <eztemplateinline name="word"><ezcontent>b</ezcontent></eztemplateinline></para>', '<para>a  <emphasis>b</emphasis> <emphasis>c</emphasis></para>'] as $stored) {
            list($corrected, $left, $reason, $after) = $this->correct($stored);

            self::assertSame([[], [], null], [$corrected, $left, $reason], $stored);
            self::assertSame($this->load($stored)->saveXML(), $after->saveXML(), $stored);
        }
    }

    public function testEveryLossIsSeen()
    {
        $before = '<para xml:id="place">one <emphasis>two</emphasis> <link xlink:href="ezurl://1">three</link></para>' . self::BOX;
        $lacking = [
            'a word' => ['two', ''],
            'a space' => ['one <', 'one<'],
            'a value' => ['A title', 'A'],
            'a target' => ['ezurl://1', 'ezurl://2'],
            'an id' => [' xml:id="place"', ''],
            'a tag' => [self::BOX, '<para>Inside</para>'],
        ];
        foreach ($lacking as $name => list($part, $replacement)) {
            self::assertStringContainsString($part, $before, $name);
            $after = $this->load(str_replace($part, $replacement, $before));
            self::assertFalse((new MissingContent())->isSameContent($this->load($before), $after), $name);
        }
    }

    private function correct(string $stored): array
    {
        $document = $this->load($stored);
        $result = (new RichText(null, null, $this->getValidator(), $this->getDefinitions()))->correctInlineTags($document);
        $after = new DOMDocument();
        $after->loadXML($document->saveXML());

        return [$result[0], $result[1], $result[2], $after];
    }

    private function getDefinitions(): array
    {
        return ['box' => ['is_inline' => false], 'word' => ['is_inline' => true]];
    }

    private function getValidator(): Validator
    {
        return new Validator([
            \dirname((new ReflectionClass(Validator::class))->getFileName(), 4) . '/bundle/Resources/richtext/schemas/docbook/ezpublish.rng',
        ]);
    }

    private function load(string $content): DOMDocument
    {
        $document = new DOMDocument();
        $document->loadXML(
            '<section xmlns="http://docbook.org/ns/docbook" xmlns:xlink="http://www.w3.org/1999/xlink"'
            . ' xmlns:ezxhtml="http://ez.no/xmlns/ezpublish/docbook/xhtml" xmlns:ezcustom="http://ez.no/xmlns/ezpublish/docbook/custom"'
            . ' version="5.0-variant ezpublish-1.0">' . $content . '</section>'
        );

        return $document;
    }

    private function getContent(DOMDocument $document): string
    {
        return implode('', array_map([$document, 'saveXML'], iterator_to_array($document->documentElement->childNodes)));
    }
}
