<?php

/**
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
namespace EzSystems\EzPlatformXmlTextFieldType\Tests\FieldType\Converter;

use DOMDocument;
use eZ\Publish\Core\FieldType\XmlText\Converter\MissingContent;
use eZ\Publish\Core\FieldType\XmlText\Converter\RichText;
use eZ\Publish\Core\FieldType\XmlText\Converter\SpaceBetweenWords;
use Ibexa\FieldTypeRichText\RichText\Validator\Validator;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Two words that have a space between them do not run together.
 */
class SpaceBetweenWordsTest extends TestCase
{
    public function testSpacesBetweenWordsAreKept()
    {
        $strong = '<emphasis role="strong">one</emphasis>';
        $texts = [
            '<paragraph><strong>one</strong> <strong>two</strong></paragraph>' => "<para>$strong <emphasis role=\"strong\">two</emphasis></para>",
            '<paragraph><strong>one</strong> <emphasize>two</emphasize> three</paragraph>' => "<para>$strong <emphasis>two</emphasis> three</para>",
            "<paragraph><strong>one</strong>\n<emphasize>two</emphasize></paragraph>" => "<para>$strong\n<emphasis>two</emphasis></para>",
            '<paragraph><link url_id="1">two</link> <strong>one</strong></paragraph>' => '<para><link xlink:href="ezurl://1" xlink:show="none">two</link> ' . $strong . '</para>',
            '<paragraph><strong>one </strong><emphasize>two</emphasize></paragraph>' => '<para><emphasis role="strong">one </emphasis><emphasis>two</emphasis></para>',
            '<paragraph><strong>one</strong><emphasize> <strong>one</strong></emphasize></paragraph>' => "<para>$strong<emphasis> $strong</emphasis></para>",
            '<paragraph>x<custom name="tag"> <strong>one</strong></custom></paragraph>' => "<para>x<eztemplateinline name=\"tag\"><ezcontent> $strong</ezcontent></eztemplateinline></para>",
            '<paragraph><strong>one</strong> <custom name="tag"/> <strong>one</strong></paragraph>' => "<para>$strong <eztemplateinline name=\"tag\"/> $strong</para>",
            '<paragraph><strong>one</strong><emphasize>two</emphasize></paragraph>' => "<para>$strong<emphasis>two</emphasis></para>",
        ];
        foreach ($texts as $stored => $expected) {
            $converted = $this->convert($stored);

            self::assertSame($expected, $converted->saveXML($converted->getElementsByTagName('para')->item(0)), $stored);
            self::assertSame([], (new MissingContent())->find($this->loadComplete($stored), $converted), $stored);
        }
    }

    /**
     * Icon fonts use the characters for private use. An icon must not be taken for a space.
     */
    public function testIconsAreKept()
    {
        $icon = html_entity_decode('&#xE000;', ENT_QUOTES, 'UTF-8');
        $next = html_entity_decode('&#xE001;', ENT_QUOTES, 'UTF-8');
        $words = "<emphasize>a</emphasize> <strong>b</strong>\n<strong>c</strong>";
        $expected = "<emphasis>a</emphasis> <emphasis role=\"strong\">b</emphasis>\n<emphasis role=\"strong\">c</emphasis>";
        foreach (['&#xE000;' => $icon, $icon => $icon, '&#57344;</strong><strong>&#xE001;' => "$icon</emphasis><emphasis role=\"strong\">$next"] as $stored => $kept) {
            $converted = $this->convert("<paragraph><strong>$stored</strong>$words</paragraph>");
            $converted->encoding = 'UTF-8';

            self::assertSame(
                "<para><emphasis role=\"strong\">$kept</emphasis>$expected</para>",
                $converted->saveXML($converted->getElementsByTagName('para')->item(0))
            );
        }
    }

    /**
     * White space between blocks is no text, and it must not become a paragraph.
     */
    public function testWhiteSpaceBetweenBlocksIsDropped()
    {
        $texts = [
            "\n  <paragraph>one</paragraph>\n\n  <paragraph>two</paragraph>\n",
            "<paragraph>\n  <ul>\n    <li>\n      <paragraph>one</paragraph>\n    </li>\n  </ul>\n</paragraph>\n<paragraph>two</paragraph>",
            "<section>\n  <header>one</header>\n  <paragraph>two</paragraph>\n</section>",
            "<paragraph>\n  <table>\n    <tr>\n      <td>\n        <paragraph>one</paragraph>\n      </td>\n    </tr>\n  </table>\n</paragraph>",
            "<paragraph>\n  <literal>one\n    two  </literal>\n</paragraph>",
            '<paragraph><custom name="divider"/> <custom name="divider"/></paragraph>',
        ];
        foreach ($texts as $stored) {
            $before = new DOMDocument();
            $before->preserveWhiteSpace = false;
            $before->loadXML($this->getField($stored));

            self::assertSame($before->saveXML(), $this->load($stored)->saveXML(), $stored);
            self::assertSame([], (new MissingContent())->find($this->loadComplete($stored), $this->convert($stored)), $stored);
        }
    }

    public function testLostSpaceIsNamed()
    {
        $stored = $this->loadComplete("<paragraph>H<custom name=\"sub\">2</custom>O <strong>one</strong> <strong>two</strong></paragraph>\n<paragraph>three</paragraph>");
        $texts = [
            '<para>H<subscript>2</subscript>O <emphasis>one</emphasis><emphasis>two</emphasis></para><para>three</para>' => ['1 space(s) between words'],
            '<para>H<subscript>2</subscript>O<emphasis>one</emphasis><emphasis>two</emphasis></para><para>three</para>' => ['2 space(s) between words'],
            '<para>H<subscript>2</subscript>O <emphasis>one</emphasis> <emphasis>two</emphasis></para><para>three</para>' => [],
            '<para>H<subscript>2</subscript>O</para><para>one</para><para>two</para><para>three</para>' => [],
        ];
        foreach ($texts as $richText => $expected) {
            $converted = new DOMDocument();
            $converted->loadXML('<section>' . $richText . '</section>');

            self::assertSame($expected, (new MissingContent())->find($stored, $converted), $richText);
        }
    }

    private function getField(string $content): string
    {
        return '<section xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/">' . $content . '</section>';
    }

    private function load(string $content): DOMDocument
    {
        $document = new DOMDocument();
        self::assertTrue((new SpaceBetweenWords())->load($this->getField($content), $document));

        return $document;
    }

    private function loadComplete(string $content): DOMDocument
    {
        $document = new DOMDocument();
        self::assertTrue($document->loadXML($this->getField($content)));

        return $document;
    }

    private function convert(string $content): DOMDocument
    {
        $schema = dirname((new ReflectionClass(Validator::class))->getFileName(), 4)
            . '/bundle/Resources/richtext/schemas/docbook/ezpublish.rng';
        $validator = new Validator([$schema]);
        $converted = new DOMDocument();
        self::assertTrue($converted->loadXML((new RichText(null, null, $validator))->convert($this->load($content))));

        return $converted;
    }
}
