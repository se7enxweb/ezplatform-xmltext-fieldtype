<?php

/**
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
namespace eZ\Publish\Core\FieldType\XmlText\Converter;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use RuntimeException;

/**
 * Without "preserveWhiteSpace", PHP also drops the space between two formatted words, and they run together. Here the
 * white space between words stays, and white space between blocks is dropped as before.
 */
class SpaceBetweenWords
{
    /**
     * Elements in a line of text, in XML text and in rich text.
     */
    const INLINE = [
        'strong', 'emphasize', 'link', 'anchor', 'embed-inline',
        'emphasis', 'subscript', 'superscript', 'phrase', 'ezembedinline', 'eztemplateinline',
    ];
    const FORMATS = ['strong', 'emphasize', 'link', 'emphasis', 'subscript', 'superscript', 'phrase'];
    const BLOCKS = [
        'paragraph', 'section', 'header', 'ul', 'ol', 'table', 'literal', 'embed',
        'para', 'title', 'itemizedlist', 'orderedlist', 'informaltable', 'blockquote', 'programlisting', 'eztemplate', 'ezembed',
    ];

    /**
     * @param string $xml
     * @param \DOMDocument $document an empty document that gets the text
     *
     * @return bool false if the text is no XML
     */
    public function load(string $xml, DOMDocument $document): bool
    {
        $complete = new DOMDocument();
        if (!$complete->loadXML($xml)) {
            return false;
        }

        $spaces = [];
        foreach ((new DOMXPath($complete))->query('//text()[not(normalize-space())]') as $node) {
            if ($this->isBetweenWords($node)) {
                $spaces[] = $node;
            }
        }
        $placeholder = $this->getUnusedCharacter($complete->textContent);
        $values = [];
        foreach ($spaces as $node) {
            $values[] = $node->nodeValue;
            $node->nodeValue = $placeholder;
        }

        $document->preserveWhiteSpace = false;
        if (!$document->loadXML($values === [] ? $xml : $complete->saveXML())) {
            return false;
        }
        if ($values !== []) {
            foreach ((new DOMXPath($document))->query('//text()[. = "' . $placeholder . '"]') as $node) {
                $node->nodeValue = array_shift($values);
            }
        }

        return true;
    }

    /**
     * Takes the place of a space while the text is read. Icon fonts use characters of this range, too.
     */
    private function getUnusedCharacter(string $text): string
    {
        for ($code = 0xE000; $code <= 0xF8FF; ++$code) {
            $character = html_entity_decode('&#' . $code . ';', ENT_QUOTES, 'UTF-8');
            if (strpos($text, $character) === false) {
                return $character;
            }
        }

        throw new RuntimeException('The text uses every character for private use.');
    }

    private function isBetweenWords(DOMNode $space): bool
    {
        if ($space->nodeType !== XML_TEXT_NODE) {
            return false;
        }
        $before = $this->getNeighbor($space, 'previousSibling');
        $after = $this->getNeighbor($space, 'nextSibling');
        if ($this->isBlock($before) || $this->isBlock($after)) {
            return false;
        }
        if ($before === null || $after === null) {
            $neighbor = $before ?? $after;

            return $neighbor instanceof DOMElement && $this->isInline($neighbor) && $this->isPartOfLine($space->parentNode);
        }

        // Empty tags alone are no words, for example two dividers
        foreach ($space->parentNode->childNodes as $node) {
            if ($node instanceof DOMElement ? $this->isInline($node) : trim($node->nodeValue) !== '') {
                return true;
            }
        }

        return false;
    }

    private function getNeighbor(DOMNode $node, string $side)
    {
        do {
            $node = $node->$side;
        } while ($node !== null && $node->nodeType === XML_COMMENT_NODE);

        return $node;
    }

    /**
     * An element that text goes on after, as opposed to a paragraph.
     */
    private function isPartOfLine(DOMNode $element): bool
    {
        if ($element->localName === 'ezcontent') {
            $element = $element->parentNode;
        }

        return \in_array($element->localName, self::FORMATS, true)
            || (\in_array($element->localName, ['custom', 'eztemplateinline'], true) && !$this->isBlock($element));
    }

    private function isInline(DOMElement $element): bool
    {
        if ($element->localName === 'custom') {
            return trim($element->textContent) !== '' && !$this->isBlock($element);
        }

        return \in_array($element->localName, self::INLINE, true) && !$this->isBlock($element);
    }

    private function isBlock($node): bool
    {
        if (!$node instanceof DOMElement) {
            return false;
        }
        if ($node->localName !== 'custom' && !\in_array($node->localName, self::INLINE, true)) {
            return true;
        }
        foreach ($node->getElementsByTagName('*') as $child) {
            if (\in_array($child->localName, self::BLOCKS, true)) {
                return true;
            }
        }

        return false;
    }
}
