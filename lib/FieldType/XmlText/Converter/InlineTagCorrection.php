<?php

/**
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
namespace eZ\Publish\Core\FieldType\XmlText\Converter;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;

/**
 * Corrects custom tags of a stored rich text that have paragraphs, but were made inline tags by an earlier conversion.
 * The definition of a tag decides, as in a new conversion. A tag that cannot be corrected stays as it is.
 */
class InlineTagCorrection
{
    const NAMESPACE_XML = 'http://www.w3.org/XML/1998/namespace';

    /**
     * The definitions of the custom tags of rich text, by name.
     *
     * @var array
     */
    private $customTags;

    public function __construct(array $customTags = [])
    {
        $this->customTags = $customTags;
    }

    /**
     * @param \DOMDocument $richText read with all its white space; it is changed
     *
     * @return string[][] the names of the corrected tags, and the tags that stay, each with the reason
     */
    public function correct(DOMDocument $richText): array
    {
        $corrected = [];
        $left = [];
        // From the outside to the inside: a tag in a corrected tag is then in a paragraph of its own
        while (($tag = $this->findNext($richText, $left)) !== null) {
            $reason = $this->correctTag($tag);
            if ($reason === null) {
                $corrected[] = $tag->getAttribute('name');
            } else {
                $left[] = [$tag, $reason];
            }
        }

        return [
            $corrected,
            array_map(static function (array $entry) {
                return $entry[0]->getAttribute('name') . ' (' . $entry[1] . ')';
            }, $left),
        ];
    }

    private function findNext(DOMDocument $document, array $left): ?DOMElement
    {
        foreach ((new DOMXPath($document))->query('//*[local-name() = "eztemplateinline"]') as $tag) {
            /** @var \DOMElement $tag */
            if ($this->getBlocks($tag) === [] || \in_array($tag, array_column($left, 0), true)) {
                continue;
            }

            return $tag;
        }

        return null;
    }

    /**
     * @return string|null the reason why the tag stays as it is
     */
    private function correctTag(DOMElement $tag): ?string
    {
        $name = $tag->getAttribute('name');
        if (!isset($this->customTags[$name])) {
            return 'no definition';
        }
        if ($this->customTags[$name]['is_inline'] ?? false) {
            return $this->unwrapParagraph($tag) ? null : 'defined as an inline tag, but it has more than one plain paragraph';
        }

        for ($element = $tag->parentNode; $element instanceof DOMElement; $element = $element->parentNode) {
            if ($element->localName === 'eztemplateinline') {
                return 'inside of an inline tag';
            }
        }
        $paragraph = $tag->parentNode;
        while ($paragraph instanceof DOMElement && $paragraph->localName === 'emphasis') {
            $paragraph = $paragraph->parentNode;
        }
        if (!$paragraph instanceof DOMElement || $paragraph->localName !== 'para') {
            return $paragraph instanceof DOMElement ? 'inside of "' . $paragraph->localName . '"' : 'not in a paragraph';
        }

        for ($element = $tag->parentNode; $element !== $paragraph->parentNode; $element = $element->parentNode) {
            if ($element->hasAttributeNS(self::NAMESPACE_XML, 'id') && !$this->hasContent($element, $tag)) {
                return 'alone in a paragraph or a format with an id';
            }
        }

        while ($tag->parentNode !== $paragraph) {
            $this->takeOut($tag);
        }
        $this->takeOut($tag);
        $this->makeBlock($tag);

        return null;
    }

    private function unwrapParagraph(DOMElement $tag): bool
    {
        $content = $this->getContent($tag);
        $elements = [];
        foreach ($content->childNodes as $node) {
            if ($node instanceof DOMElement) {
                $elements[] = $node;
            } elseif (trim($node->textContent) !== '') {
                return false;
            }
        }
        if (\count($elements) !== 1 || $elements[0]->localName !== 'para' || $elements[0]->attributes->length > 0
            || $this->hasBlocks($elements[0])
        ) {
            return false;
        }
        foreach (iterator_to_array($content->childNodes) as $node) {
            if ($node !== $elements[0]) {
                $content->removeChild($node);
            }
        }
        while ($elements[0]->firstChild !== null) {
            $content->insertBefore($elements[0]->firstChild, $elements[0]);
        }
        $content->removeChild($elements[0]);

        return true;
    }

    /**
     * Divides the parent of the tag: what is before and after the tag keeps the format.
     */
    private function takeOut(DOMElement $tag): void
    {
        $parent = $tag->parentNode;
        $after = $parent->cloneNode(false);
        while ($tag->nextSibling !== null) {
            $after->appendChild($tag->nextSibling);
        }
        $parent->parentNode->insertBefore($tag, $parent->nextSibling);

        $hasBefore = $this->hasContent($parent);
        if ($this->hasContent($after)) {
            if ($hasBefore) {
                // An id belongs to one element only
                $after->removeAttributeNS(self::NAMESPACE_XML, 'id');
            }
            $tag->parentNode->insertBefore($after, $tag->nextSibling);
        }
        if (!$hasBefore) {
            $parent->parentNode->removeChild($parent);
        }
    }

    private function hasContent(DOMElement $element, ?DOMElement $except = null): bool
    {
        foreach ($element->childNodes as $node) {
            if ($node === $except) {
                continue;
            }
            if ($node instanceof DOMElement
                ? $node->localName !== 'emphasis' || $this->hasContent($node, $except)
                : $node->nodeType === XML_COMMENT_NODE || trim($node->nodeValue) !== ''
            ) {
                return true;
            }
        }

        return false;
    }

    private function makeBlock(DOMElement $tag): void
    {
        $prefix = $tag->prefix === null || $tag->prefix === '' ? '' : $tag->prefix . ':';
        $block = $tag->ownerDocument->createElementNS($tag->namespaceURI, $prefix . 'eztemplate');
        foreach (iterator_to_array($tag->attributes) as $attribute) {
            $block->setAttributeNS($attribute->namespaceURI, $attribute->nodeName, $attribute->value);
        }
        while ($tag->firstChild !== null) {
            $block->appendChild($tag->firstChild);
        }
        $tag->parentNode->replaceChild($block, $tag);
    }

    /**
     * The blocks of a custom tag in the element count for that tag only.
     */
    private function hasBlocks(DOMElement $element): bool
    {
        foreach ($element->childNodes as $node) {
            if ($node instanceof DOMElement && $node->localName !== 'eztemplateinline'
                && (\in_array($node->localName, MissingContent::BLOCKS, true) || $this->hasBlocks($node))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return \DOMNode[]
     */
    private function getBlocks(DOMElement $tag): array
    {
        $content = $this->getContent($tag);

        return $content === null ? [] : array_filter(iterator_to_array($content->childNodes), static function (DOMNode $node) {
            return $node instanceof DOMElement && \in_array($node->localName, MissingContent::BLOCKS, true);
        });
    }

    private function getContent(DOMElement $tag): ?DOMElement
    {
        foreach ($tag->childNodes as $node) {
            if ($node instanceof DOMElement && $node->localName === 'ezcontent') {
                return $node;
            }
        }

        return null;
    }
}
