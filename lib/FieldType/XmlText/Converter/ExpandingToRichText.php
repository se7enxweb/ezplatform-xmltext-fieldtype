<?php

/**
 * This file is part of the eZ Platform XmlText Field Type package.
 *
 * @copyright Copyright (C) eZ Systems AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
namespace eZ\Publish\Core\FieldType\XmlText\Converter;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;

/**
 * Class ExpandingToRichText.
 *
 * This class is used when preparing for xslt transformation of ezxmltext to richtext.
 */
class ExpandingToRichText extends Expanding
{
    /**
     * Holds map of the elements that expand the paragraph.
     *
     * Name of the element is first level key, second level keys
     * hold names of the elements that CAN wrap it, and which will be kept
     * as wrappers when paragraph is expanded.
     *
     * @var array
     */
    protected $containmentMap = [
        'embed' => [
            'link' => true,
        ],
        'table' => [],
        'literal' => [],
        'header' => [],
    ];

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

    public function convert(DOMDocument $document)
    {
        $this->separateBlockCustomTags($document);
        parent::convert($document);
    }

    /**
     * A block custom tag gets a paragraph of its own. Otherwise it would become an inline tag, which cannot have
     * paragraphs, or the text next to it would lose its paragraph.
     */
    private function separateBlockCustomTags(DOMDocument $document)
    {
        // From the inside to the outside: afterwards the tag is next to the lines and the formatted text, directly in
        // the paragraph. A tag in a link stays there, because its link would be lost.
        foreach (['//strong | //emphasize | //line', '//paragraph'] as $expression) {
            foreach (array_reverse(iterator_to_array((new DOMXPath($document))->query($expression))) as $element) {
                $this->separateBlockCustomTagsOf($element, $element->localName === 'paragraph');
            }
        }
    }

    private function separateBlockCustomTagsOf(DOMElement $element, $wrap)
    {
        $parts = [];
        $hasTag = false;
        foreach (iterator_to_array($element->childNodes) as $child) {
            if ($child instanceof DOMElement && $this->isInlineByDefinition($child) === false) {
                $parts[] = $child;
                $hasTag = true;
            } elseif ($parts === [] || $parts[\count($parts) - 1] instanceof DOMElement) {
                $parts[] = [$child];
            } else {
                $parts[\count($parts) - 1][] = $child;
            }
        }
        if (!$hasTag || ($wrap && \count($parts) === 1)) {
            return;
        }

        $isFirst = true;
        foreach ($parts as $part) {
            if ($part instanceof DOMElement && !$wrap) {
                $element->parentNode->insertBefore($part, $element);
                continue;
            }
            $nodes = $part instanceof DOMElement ? [$part] : $part;
            if (!$part instanceof DOMElement && trim(implode('', array_map(static function (DOMNode $node) {
                return $node instanceof DOMElement ? 'element' : $node->textContent;
            }, $part))) === '') {
                continue;
            }
            $copy = $element->cloneNode(false);
            if (!$isFirst) {
                // An id belongs to one element only
                $copy->removeAttributeNS('http://ez.no/namespaces/ezpublish3/xhtml/', 'id');
            }
            $isFirst = false;
            foreach ($nodes as $node) {
                $copy->appendChild($node);
            }
            $element->parentNode->insertBefore($copy, $element);
        }
        $element->parentNode->removeChild($element);
    }

    /**
     * @return bool|null null if the element is no custom tag, or no definition has its name
     */
    private function isInlineByDefinition(DOMElement $element)
    {
        $name = $element->getAttribute('name');
        if ($element->localName !== 'custom' || !isset($this->customTags[$name])) {
            return null;
        }

        return (bool)($this->customTags[$name]['is_inline'] ?? false);
    }

    /**
     * Checks whether a paragraph can be considered as temporary and can then be
     * ignored later.
     *
     * @param \DOMElement $paragraph
     * @return bool
     */
    protected function isTemporary(DOMElement $paragraph)
    {
        // The definition of the tag decides, if there is one. Without a definition, the marker of the paragraph does.
        if ($this->containsCustomTag($paragraph)) {
            $isInline = $this->isInlineByDefinition($paragraph->childNodes->item(0));
            if ($isInline === false || ($isInline === true && !$this->containsBlock($paragraph))) {
                return !$isInline;
            }
        }

        return
            $paragraph->hasAttribute('xmlns:tmp')
            && !$this->containsText($paragraph)
            && (
                $this->containsBlock($paragraph)
                || $this->containsCustomTag($paragraph)
                || $this->isEmpty($paragraph)
            )
            ;
    }

    protected function containsCustomTag(DOMElement $paragraph)
    {
        //Safety pin; Custom tags should be the only element inside the paragraph
        // Also, paragraph might be empty...
        if ($paragraph->childNodes->length !== 1) {
            return false;
        }
        if ($paragraph->childNodes->item(0)->localName === 'custom') {
            return true;
        }

        return false;
    }

    protected function containsText(DOMElement $paragraph)
    {
        foreach ($paragraph->childNodes as $child) {
            if ($child instanceof \DOMText) {
                return true;
            } elseif ($child instanceof \DOMElement) {
                switch ($child->localName) {
                    case 'strong':
                    case 'emphasize':
                    case 'underline':
                    case 'link':
                        return true;
                    case 'custom':
                        switch ($child->getAttribute('name')) {
                            case 'underline':
                            case 'strike':
                            case 'sub':
                            case 'sup':
                                return true;
                        }
                        break;
                }
            }
        }

        return false;
    }
}
