<?php

/**
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
namespace eZ\Publish\Core\FieldType\XmlText\Converter;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Compares a stored text with its rich text, so that nothing is replaced by a result that lacks a part of it.
 */
class MissingContent
{
    const NAMESPACE_CUSTOM = 'http://ez.no/namespaces/ezpublish3/custom/';

    /**
     * Custom tags that become elements of rich text, or a class and an alignment of the tag.
     */
    const NOT_TEMPLATES = ['quote', 'underline', 'strike', 'sub', 'sup'];
    const ELEMENTS = ['blockquote' => 'quote', 'subscript' => 'sub', 'superscript' => 'sup'];
    const ROLES = ['underlined' => 'underline', 'strikedthrough' => 'strike'];
    const NOT_VALUES = ['class', 'align'];

    const BLOCKS = [
        'para', 'title', 'itemizedlist', 'orderedlist', 'table', 'informaltable', 'blockquote', 'programlisting',
        'eztemplate', 'ezembed',
    ];

    /**
     * @param \DOMDocument $stored the text as it was before the conversion, with all its white space
     * @param \DOMDocument $converted
     *
     * @return string[] what is missing, without the text itself, because it goes into logs
     */
    public function find(DOMDocument $stored, DOMDocument $converted): array
    {
        $missing = [];
        $texts = $this->countMissingTexts($stored, $converted);
        if ($texts > 0) {
            $missing[] = sprintf('%d piece(s) of text', $texts);
        }

        $spaces = $this->countMissingSpaces($stored, $converted);
        if ($spaces > 0) {
            $missing[] = sprintf('%d space(s) between words', $spaces);
        }

        $after = $this->countValues($converted);
        foreach ($this->countStoredValues($stored) as $key => $count) {
            list($tag, $name) = explode("\n", $key);
            if ($count > ($after[$key] ?? 0)) {
                $missing[] = sprintf('the value "%s" of the custom tag "%s"', $name, $tag);
            }
        }

        return array_values(array_unique($missing));
    }

    /**
     * An inline tag with paragraphs in it is stored, but the editor loses its values. It is a block tag that nobody
     * defined, or one inside of a link or a heading.
     *
     * @return string[] the names of the tags
     */
    public function findInlineTagsWithBlocks(DOMDocument $converted): array
    {
        $names = [];
        $blocks = implode(' or ', array_map(static function ($name) {
            return 'local-name() = "' . $name . '"';
        }, self::BLOCKS));
        $expression = '//*[local-name() = "eztemplateinline"][*[local-name() = "ezcontent"]/*[' . $blocks . ']]';
        foreach ((new DOMXPath($converted))->query($expression) as $tag) {
            /** @var \DOMElement $tag */
            $names[] = $tag->getAttribute('name');
        }

        return array_values(array_unique($names));
    }

    /**
     * A quote or a text format keeps its own values as attributes, but not every value has a place there.
     *
     * @return string[] the tag and the name of each value that the rich text does not have
     */
    public function findValuesNotKept(DOMDocument $stored, DOMDocument $converted): array
    {
        $before = [];
        foreach ($stored->getElementsByTagName('custom') as $tag) {
            /** @var \DOMElement $tag */
            if (!\in_array($tag->getAttribute('name'), self::NOT_TEMPLATES, true)) {
                continue;
            }
            foreach ($tag->attributes as $attribute) {
                if ($attribute->namespaceURI === self::NAMESPACE_CUSTOM && trim($attribute->value) !== '') {
                    $before[] = $this->getKey($tag->getAttribute('name'), $attribute->localName, $attribute->value);
                }
            }
        }

        $after = [];
        foreach ((new DOMXPath($converted))->query('//*[local-name() = "ezattribute"]/*[local-name() = "ezvalue"]') as $value) {
            /** @var \DOMElement $value */
            $element = $value->parentNode->parentNode;
            if ($element instanceof DOMElement) {
                $name = self::ELEMENTS[$element->localName] ?? self::ROLES[$element->getAttribute('role')] ?? '';
                $after[] = $this->getKey($name, $value->getAttribute('key'), $value->textContent);
            }
        }

        $names = [];
        $after = array_count_values($after);
        foreach (array_count_values($before) as $key => $count) {
            if ($count > ($after[$key] ?? 0)) {
                list($tag, $name) = explode("\n", $key);
                $names[] = sprintf('%s, value "%s"', $tag, $name);
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Tags of a stored rich text that may have lost their text in an earlier conversion. An empty tag can be intended.
     *
     * @return string[][] the names of inline tags with paragraphs, and of tags with values but without content
     */
    public function findTagsToLookAt(DOMDocument $richText): array
    {
        $empty = [];
        $expression = '//*[local-name() = "eztemplate" or local-name() = "eztemplateinline"]'
            . '[*[local-name() = "ezconfig"]/*[local-name() = "ezvalue"][normalize-space() != ""]]'
            . '[not(*[local-name() = "ezcontent"]//text()[normalize-space(translate(., "' . "\u{a0}" . '", " ")) != ""])]'
            . '[not(*[local-name() = "ezcontent"]//*[local-name() = "ezembed" or local-name() = "ezembedinline"'
            . ' or local-name() = "eztemplate" or local-name() = "eztemplateinline"])]';
        foreach ((new DOMXPath($richText))->query($expression) as $tag) {
            /** @var \DOMElement $tag */
            $empty[] = $tag->getAttribute('name');
        }

        return [$this->findInlineTagsWithBlocks($richText), array_values(array_unique($empty))];
    }

    /**
     * Compares a rich text before and after the correction of its inline tags. Only paragraphs and formats may have been
     * divided, and inline tags may have become block tags.
     */
    public function isSameContent(DOMDocument $before, DOMDocument $after): bool
    {
        return implode('', $this->getTexts($before, '//text()')) === implode('', $this->getTexts($after, '//text()'))
            && $this->countMissingSpaces($before, $after) === 0
            && $this->countValues($before) == $this->countValues($after)
            && $this->countElements($before) == $this->countElements($after);
    }

    /**
     * @return int[] how often each element with the same attributes is there, and each id
     */
    private function countElements(DOMDocument $document): array
    {
        $elements = [];
        foreach ((new DOMXPath($document))->query('//*') as $element) {
            /** @var \DOMElement $element */
            $id = $element->getAttributeNS('http://www.w3.org/XML/1998/namespace', 'id');
            if ($id !== '') {
                $elements[] = 'id ' . $id;
            }
            if (\in_array($element->localName, ['para', 'emphasis'], true)) {
                continue;
            }
            $attributes = [];
            foreach ($element->attributes as $attribute) {
                $attributes[] = $attribute->nodeName . '=' . $attribute->value;
            }
            sort($attributes);
            $name = $element->localName === 'eztemplateinline' ? 'eztemplate' : $element->localName;
            $elements[] = $name . ' ' . implode(' ', $attributes);
        }

        return array_count_values($elements);
    }

    private function countMissingTexts(DOMDocument $stored, DOMDocument $converted): int
    {
        // Values of tags are compared on their own
        $before = $this->getTexts($stored, '//text()');
        $after = implode('', $this->getTexts($converted, '//text()[not(ancestor::*[local-name() = "ezconfig" or local-name() = "ezattribute"])]'));
        $all = implode('', $before);
        if ($all === $after) {
            return 0;
        }

        $missing = 0;
        foreach (array_unique($before) as $text) {
            $missing += max(0, substr_count($all, $text) - substr_count($after, $text));
        }

        return $missing;
    }

    /**
     * @return string[] without white space, which the conversion may change
     */
    private function getTexts(DOMDocument $document, string $expression): array
    {
        $texts = [];
        foreach ((new DOMXPath($document))->query($expression) as $node) {
            $text = preg_replace('/[\s\x{00a0}]+/u', '', $node->nodeValue);
            if ($text !== '' && $text !== null) {
                $texts[] = $text;
            }
        }

        return $texts;
    }

    /**
     * Two words that had white space between them run together if the rich text has neither white space nor the border
     * of a block in this place.
     */
    private function countMissingSpaces(DOMDocument $stored, DOMDocument $converted): int
    {
        list($before, $spaces) = $this->getPlacesOfSpaces($stored, false);
        list($after, $separated) = $this->getPlacesOfSpaces($converted, true);

        // Only the same text has the same places. Missing text is reported on its own.
        return $before === $after ? \count(array_diff_key($spaces, $separated)) : 0;
    }

    /**
     * @return array the text without white space, and the places in it that have white space before them
     */
    private function getPlacesOfSpaces(DOMDocument $document, bool $withBlocks): array
    {
        $text = '';
        $places = [];
        $expression = '//node()[self::* or self::text()][not(ancestor-or-self::*[local-name() = "ezconfig" or local-name() = "ezattribute"])]';
        foreach ((new DOMXPath($document))->query($expression) as $node) {
            if ($node instanceof DOMElement) {
                if ($withBlocks && !\in_array($node->localName, SpaceBetweenWords::INLINE, true)) {
                    $places[\strlen($text)] = true;
                    $places[\strlen($text . preg_replace('/[\s\x{00a0}]+/u', '', $this->getTextOf($node)))] = true;
                }
                continue;
            }
            foreach (preg_split('/([\s\x{00a0}]+)/u', $node->nodeValue, -1, PREG_SPLIT_DELIM_CAPTURE) as $number => $part) {
                if ($number % 2 === 0) {
                    $text .= $part;
                } else {
                    $places[\strlen($text)] = true;
                }
            }
        }
        unset($places[0], $places[\strlen($text)]);

        return [$text, $places];
    }

    private function getTextOf(DOMElement $element): string
    {
        $text = '';
        $expression = './/text()[not(ancestor::*[local-name() = "ezconfig" or local-name() = "ezattribute"])]';
        foreach ((new DOMXPath($element->ownerDocument))->query($expression, $element) as $node) {
            $text .= $node->nodeValue;
        }

        return $text;
    }

    private function countStoredValues(DOMDocument $document): array
    {
        $values = [];
        foreach ($document->getElementsByTagName('custom') as $tag) {
            /** @var \DOMElement $tag */
            if (\in_array($tag->getAttribute('name'), self::NOT_TEMPLATES, true)) {
                continue;
            }
            foreach ($tag->attributes as $attribute) {
                if ($attribute->namespaceURI === self::NAMESPACE_CUSTOM && !\in_array($attribute->localName, self::NOT_VALUES, true)) {
                    $values[] = $this->getKey($tag->getAttribute('name'), $attribute->localName, $attribute->value);
                }
            }
        }

        return array_count_values($values);
    }

    private function countValues(DOMDocument $document): array
    {
        $values = [];
        foreach ((new DOMXPath($document))->query('//*[local-name() = "ezconfig"]/*[local-name() = "ezvalue"]') as $value) {
            /** @var \DOMElement $value */
            $tag = $value->parentNode->parentNode;
            if ($tag instanceof DOMElement) {
                $values[] = $this->getKey($tag->getAttribute('name'), $value->getAttribute('key'), $value->textContent);
            }
        }

        return array_count_values($values);
    }

    private function getKey(string $tag, string $name, string $value): string
    {
        return $tag . "\n" . $name . "\n" . preg_replace('/\s+/', ' ', trim($value));
    }
}
