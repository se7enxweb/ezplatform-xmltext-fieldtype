<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace EzSystems\EzPlatformXmlTextFieldType\Tests\FieldType;

use eZ\Publish\Core\FieldType\XmlText\Type;
use eZ\Publish\SPI\Persistence\Content\FieldValue;
use PHPUnit\Framework\TestCase;

/**
 * Page templates ask the field type whether a field is empty.
 */
final class UnreadableFieldTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function getStoredTexts(): iterable
    {
        yield 'unreadable' => ['<section><paragraph>a <strong>b</paragraph></section>', true];
        yield 'no XML' => ['a', true];
        yield 'without content' => ['<section/>', true];
        yield 'with content' => ['<section><paragraph>a</paragraph></section>', false];
    }

    /**
     * @dataProvider getStoredTexts
     */
    public function testUnreadableFieldIsEmpty(string $stored, bool $expected): void
    {
        $type = new Type();
        // As without debug mode: PHP warns about unreadable XML and goes on
        $useErrors = libxml_use_internal_errors(true);
        try {
            $value = $type->fromPersistenceValue(new FieldValue(['data' => $stored]));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($useErrors);
        }

        self::assertSame($expected, $type->isEmptyValue($value));
    }
}
