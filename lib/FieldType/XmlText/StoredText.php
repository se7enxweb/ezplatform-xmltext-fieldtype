<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
namespace eZ\Publish\Core\FieldType\XmlText;

use DOMDocument;

/**
 * Reads stored texts. A text that is no valid XML can only be shown as an empty document.
 *
 * @internal
 */
final class StoredText
{
    /**
     * An empty text and an XML declaration without a document hold nothing.
     */
    public static function isBlank(string $text): bool
    {
        return preg_match('~^\s*(<\?xml[^>]*\?>)?\s*$~D', $text) === 1;
    }

    /**
     * Returns the document of a text, or null if the text cannot be read.
     *
     * A blank text gives an empty document.
     *
     * @param string[] $errors
     */
    public static function load(string $text, array &$errors = []): ?DOMDocument
    {
        if (self::isBlank($text)) {
            $text = Value::EMPTY_VALUE;
        }

        $document = new DOMDocument();
        $useInternalErrors = libxml_use_internal_errors(true);
        try {
            libxml_clear_errors();
            $isLoaded = $document->loadXML($text);
            foreach (libxml_get_errors() as $error) {
                // Further lines can hold parts of the text
                $errors[] = sprintf('[line %d] %s', $error->line, strtok(trim($error->message), "\n"));
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($useInternalErrors);
        }

        return $isLoaded && $document->documentElement !== null ? $document : null;
    }

    /**
     * Writes what XML does not allow as character references. XML does not allow these references either, so nobody can
     * save the text by sending it back.
     */
    public static function escape(string $text): string
    {
        if (preg_match('//u', $text) !== 1) {
            // Bytes that are not UTF-8 become DC80 to DCFF, which are no characters
            $text = (string)preg_replace_callback(
                '/[\x00-\x7F]++|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}'
                . '|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}'
                . '|\xF4[\x80-\x8F][\x80-\xBF]{2}|([\x80-\xFF])/',
                static function (array $match): string {
                    return isset($match[1]) ? sprintf('&#xDC%02X;', ord($match[1])) : $match[0];
                },
                $text
            );
        }

        $text = (string)preg_replace_callback(
            '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u',
            static function (array $match): string {
                return sprintf('&#x%X;', mb_ord($match[0], 'UTF-8'));
            },
            $text
        );

        // In a CDATA section or a comment a reference is plain text
        return self::load($text) === null ? $text : $text . '&#x0;';
    }
}
