<?php

/**
 * This file is part of the eZ Platform XmlText Field Type package.
 *
 * @copyright Copyright (C) eZ Systems AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 *
 * @version //autogentag//
 */
namespace eZ\Publish\Core\FieldType\XmlText;

use eZ\Publish\Core\FieldType\Value as BaseValue;
use DOMDocument;

/**
 * Value for XmlText field type.
 */
class Value extends BaseValue
{
    const EMPTY_VALUE = <<<EOT
<?xml version="1.0" encoding="utf-8"?>
<section/>
EOT;

    /**
     * XML content as DOMDocument.
     *
     * @var \DOMDocument
     */
    public $xml;

    /**
     * @var string|null
     */
    private $unreadableText;

    /**
     * Initializes a new XmlText Value object with $xmlDoc in.
     *
     * @param \DOMDocument|string $xmlDoc
     */
    public function __construct($xmlDoc = null)
    {
        if ($xmlDoc instanceof DOMDocument) {
            $this->xml = $xmlDoc;
        } else {
            // A text that is no valid XML gives a document without an element. Type::validate() refuses it.
            $document = StoredText::load($xmlDoc === null ? self::EMPTY_VALUE : (string)$xmlDoc);
            $this->xml = $document === null ? new DOMDocument() : $document;
        }
    }

    /**
     * Creates the value of a stored text. If it is no valid XML, it is shown as an empty document and stored as it was.
     *
     * Only for texts that come from the storage: such a text is not refused.
     */
    public static function fromStoredText($text)
    {
        // Such a text holds nothing
        if (StoredText::isBlank($text)) {
            return new self();
        }

        $value = new self($text);
        if ($value->xml->documentElement === null) {
            $value = new self();
            $value->unreadableText = $text;
        }

        return $value;
    }

    /**
     * Returns the stored text if it is no valid XML and nobody has given the document a new content.
     *
     * @return string|null
     */
    public function getUnreadableText()
    {
        $element = $this->xml === null ? null : $this->xml->documentElement;

        return $element !== null && $element->hasChildNodes() ? null : $this->unreadableText;
    }

    /**
     * @see \eZ\Publish\Core\FieldType\Value
     */
    public function __toString()
    {
        return isset($this->xml) ? (string)$this->xml->saveXML() : self::EMPTY_VALUE;
    }
}
