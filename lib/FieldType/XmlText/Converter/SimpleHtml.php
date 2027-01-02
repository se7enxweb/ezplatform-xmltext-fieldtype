<?php

/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\FieldType\XmlText\Converter;

use DOMElement;
use DOMNode;
use DOMText;

/**
 * Shows an XML text in a simple form, without any stylesheet.
 *
 * It writes a fixed list of elements and none of the stored attributes. All text is escaped.
 */
final class SimpleHtml
{
    private const ELEMENTS = [
        'paragraph' => 'p',
        'strong' => 'strong',
        'emphasize' => 'em',
        'ul' => 'ul',
        'ol' => 'ol',
        'li' => 'li',
        'table' => 'table',
        'tr' => 'tr',
        'th' => 'th',
        'td' => 'td',
    ];

    public function convert(DOMNode $node): string
    {
        if ($node instanceof DOMText) {
            return htmlspecialchars($node->data, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
        if ($this->isLeftOut($node)) {
            return '';
        }

        $html = '';
        foreach ($node->childNodes as $child) {
            $html .= $this->convert($child);
        }
        if (!$node instanceof DOMElement) {
            return $html;
        }
        // a line break only between two lines, as in the stylesheet of this package
        if ($node->localName === 'line') {
            return ($this->followsALine($node) ? '<br>' : '') . $html;
        }

        $name = $this->getElementName($node);

        return $name === null ? $html : "<$name>$html</$name>";
    }

    /**
     * Their content is meant for the stylesheets, or it is HTML.
     */
    private function isLeftOut(DOMNode $node): bool
    {
        if (!$node instanceof DOMElement) {
            return $node->nodeType !== XML_DOCUMENT_NODE;
        }

        return \in_array($node->localName, ['embed', 'embed-inline'], true)
            || ($node->localName === 'literal' && $node->getAttribute('class') === 'html');
    }

    private function followsALine(DOMElement $node): bool
    {
        for ($before = $node->previousSibling; $before !== null; $before = $before->previousSibling) {
            if ($before instanceof DOMElement) {
                return $before->localName === 'line';
            }
        }

        return false;
    }

    private function getElementName(DOMElement $node): ?string
    {
        if ($node->localName === 'header') {
            $level = 0;
            for ($parent = $node->parentNode; $parent !== null; $parent = $parent->parentNode) {
                $level += $parent->localName === 'section' ? 1 : 0;
            }

            return 'h' . max(1, min(6, $level));
        }
        if ($node->localName === 'paragraph' && $node->hasAttribute('ez-temporary')) {
            return null;
        }

        return self::ELEMENTS[$node->localName] ?? null;
    }
}
