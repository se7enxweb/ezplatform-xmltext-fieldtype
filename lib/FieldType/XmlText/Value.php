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

use DOMDocument;
use Ibexa\Core\FieldType\Value as BaseValue;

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
            $document = StoredText::load((string)$xmlDoc);
            if ($document === null) {
                // Shown as an empty document and stored as it was
                $this->unreadableText = (string)$xmlDoc;
                $document = StoredText::load(self::EMPTY_VALUE);
            }
            $this->xml = $document;
        }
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
