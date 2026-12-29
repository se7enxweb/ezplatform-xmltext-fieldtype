<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace EzSystems\Tests\EzPlatformXmlTextFieldType\FieldType;

use eZ\Publish\Core\FieldType\XmlText\Type;
use Ibexa\Contracts\Core\FieldType\Value;
use Ibexa\Contracts\Core\Persistence\Content\FieldValue;
use Ibexa\Contracts\Core\Repository\FieldTypeService;
use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Core\Repository\Values\Content\Field;
use Ibexa\Core\Helper\FieldHelper;
use Ibexa\Core\Helper\FieldsGroups\FieldsGroupsList;
use Ibexa\Core\Helper\TranslationHelper;
use Ibexa\Core\MVC\Symfony\Templating\Twig\Extension\ContentExtension;
use Ibexa\Core\Repository\Values\Content\Content;
use Ibexa\Core\Repository\Values\ContentType\ContentType;
use Ibexa\Core\Repository\Values\ContentType\FieldDefinition;
use Ibexa\Core\Repository\Values\ContentType\FieldDefinitionCollection;
use Ibexa\Core\Repository\Values\ContentType\FieldType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * A page template asks whether a field is empty, before the field was converted.
 */
final class UnreadableFieldTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function getStoredTexts(): iterable
    {
        yield 'unreadable' => ['<section><paragraph>a <strong>b</paragraph></section>', 'empty'];
        yield 'no XML' => ['a', 'empty'];
        yield 'without content' => ['<section/>', 'empty'];
        yield 'with content' => ['<section><paragraph>a</paragraph></section>', 'content'];
    }

    #[DataProvider('getStoredTexts')]
    public function testTemplateCanAskWhetherTheFieldIsEmpty(string $stored, string $expected): void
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

        self::assertSame($expected, $this->render($type, $value));
    }

    private function render(Type $type, Value $value): string
    {
        $content = new Content([
            'contentType' => new ContentType([
                'fieldDefinitions' => new FieldDefinitionCollection([
                    new FieldDefinition(['identifier' => 'body', 'fieldTypeIdentifier' => 'ezxmltext']),
                ]),
            ]),
        ]);
        $translationHelper = $this->createStub(TranslationHelper::class);
        $translationHelper->method('getTranslatedField')->willReturn(
            new Field(['fieldDefIdentifier' => 'body', 'value' => $value])
        );
        $fieldTypeService = $this->createStub(FieldTypeService::class);
        $fieldTypeService->method('getFieldType')->willReturn(new FieldType($type));

        $twig = new Environment(new ArrayLoader([
            'page' => "{{ ibexa_field_is_empty(content, 'body') ? 'empty' : 'content' }}",
        ]));
        $twig->addExtension(new ContentExtension(
            $this->createStub(Repository::class),
            $translationHelper,
            new FieldHelper($translationHelper, $fieldTypeService),
            $this->createStub(FieldsGroupsList::class)
        ));

        return $twig->render('page', ['content' => $content]);
    }
}
