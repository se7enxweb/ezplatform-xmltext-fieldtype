<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace EzSystems\Tests\EzPlatformXmlTextFieldType\FieldType;

use DOMDocument;
use eZ\Publish\Core\FieldType\XmlText\FormType;
use eZ\Publish\Core\FieldType\XmlText\SearchField;
use eZ\Publish\Core\FieldType\XmlText\Type;
use eZ\Publish\Core\FieldType\XmlText\Value;
use eZ\Publish\Core\FieldType\XmlText\XmlTextStorage;
use eZ\Publish\Core\FieldType\XmlText\XmlTextStorage\Gateway;
use Ibexa\Contracts\Core\Persistence\Content\ContentInfo;
use Ibexa\Contracts\Core\Persistence\Content\Field;
use Ibexa\Contracts\Core\Persistence\Content\FieldValue;
use Ibexa\Contracts\Core\Persistence\Content\Type\FieldDefinition as PersistenceFieldDefinition;
use Ibexa\Contracts\Core\Persistence\Content\VersionInfo;
use Ibexa\Contracts\Core\Repository\Exceptions\InvalidArgumentException;
use Ibexa\Contracts\Core\Repository\FieldTypeService;
use Ibexa\Core\Repository\Values\ContentType\FieldDefinition;
use Ibexa\Core\Repository\Values\ContentType\FieldType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Forms;

/**
 * A stored text that is no valid XML is shown as an empty document. It is the only copy of what somebody wrote.
 */
final class UnreadableFieldTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function provideUnreadableTexts(): iterable
    {
        yield 'element that is not closed' => ['<section><paragraph>first <strong>second</paragraph></section>'];
        yield 'control character' => ["<section><paragraph>first \x0Bsecond</paragraph></section>"];
        yield 'control character in CDATA' => ["<section><paragraph><![CDATA[first \x0Bsecond]]></paragraph></section>"];
        yield 'entity of HTML' => ['<section><paragraph>first&nbsp;second</paragraph></section>'];
        yield 'ampersand' => ['<section><paragraph>first & second</paragraph></section>'];
        yield 'wrong encoding' => ["<section><paragraph>first caf\xE9</paragraph></section>"];
        yield 'text cut off' => ['<section><paragraph>first'];
        yield 'plain text' => ['first second'];
    }

    #[DataProvider('provideUnreadableTexts')]
    public function testTextStaysAsItIsStored(string $text): void
    {
        $type = new Type();
        $gateway = $this->createMock(Gateway::class);
        $gateway->expects($this->never())->method($this->anything());
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(
            'XmlText document cannot be read',
            self::callback(static function (array $context): bool {
                self::assertStringNotContainsString('first', implode('', $context['errors']));
                unset($context['errors']);

                return $context === ['contentId' => 1, 'versionNo' => 2, 'languageCode' => 'eng-GB', 'fieldId' => 3];
            })
        );
        $storage = new XmlTextStorage($gateway, $logger);
        $version = new VersionInfo(['versionNo' => 2, 'contentInfo' => new ContentInfo(['id' => 1])]);
        $field = new Field(['id' => 3, 'languageCode' => 'eng-GB', 'value' => new FieldValue(['data' => $text])]);

        $storage->getFieldData($version, $field);
        self::assertSame($text, $field->value->data);

        $value = $type->fromPersistenceValue($field->value);
        self::assertStringNotContainsString('first', (string)$value);
        self::assertFalse($type->isEmptyValue($value));
        self::assertSame([], $type->validate(new FieldDefinition(), $value));
        self::assertSame('', $type->getName($value, new FieldDefinition(), 'eng-GB'));

        $field->value = $type->toPersistenceValue($value);
        self::assertNotTrue($storage->storeFieldData($version, $field));
        self::assertSame($text, $field->value->data);
    }

    #[DataProvider('provideUnreadableTexts')]
    public function testHashFitsIntoXmlAndJsonAndIsRefused(string $text): void
    {
        $type = new Type();
        $hash = $type->toHash($type->fromPersistenceValue(new FieldValue(['data' => $text])));

        self::assertStringContainsString('first', $hash['xml']);
        self::assertSame($hash, json_decode(json_encode($hash, JSON_THROW_ON_ERROR), true));
        $answer = new DOMDocument('1.0', 'UTF-8');
        $answer->appendChild($answer->createElement('value'))->appendChild($answer->createCDATASection($hash['xml']));
        $read = new DOMDocument();
        self::assertTrue($read->loadXML((string)$answer->saveXML()));
        self::assertSame($hash['xml'], $read->textContent);

        $this->expectException(InvalidArgumentException::class);
        $type->fromHash($hash);
    }

    #[DataProvider('provideUnreadableTexts')]
    public function testUntouchedTextInTheEditFormIsKept(string $text): void
    {
        $value = Value::fromStoredText($text);
        $form = $this->createForm($value);

        $form->submit(['xml' => str_replace("\n", "\r\n", $form->get('xml')->getViewData())]);

        self::assertTrue($form->isSynchronized());
        self::assertSame($value, $form->getData());
    }

    public function testEditFormRefusesAnUnreadableChangeByName(): void
    {
        $form = $this->createForm(Value::fromStoredText('<section><paragraph>first'));

        $form->submit(['xml' => '<section><paragraph>other']);

        self::assertFalse($form->isSynchronized());
        self::assertSame(
            ['{{ field }}' => 'Body'],
            $form->getTransformationFailure()?->getInvalidMessageParameters()
        );
    }

    public function testCorrectedTextIsAccepted(): void
    {
        $form = $this->createForm(Value::fromStoredText('<section><paragraph>first'));

        $form->submit(['xml' => '<section><paragraph>first</paragraph></section>']);

        self::assertTrue($form->isSynchronized());
        self::assertNull($form->getData()->getUnreadableText());
        self::assertStringContainsString('<paragraph>first</paragraph>', (string)$form->getData());
    }

    public function testBlankTextsAreEmpty(): void
    {
        $type = new Type();

        self::assertTrue($type->isEmptyValue(new Value()));
        self::assertTrue($type->isEmptyValue(Value::fromStoredText('')));
        self::assertTrue($type->isEmptyValue(new Value('<section/>')));
        self::assertTrue($type->isEmptyValue(Value::fromStoredText("<?xml version=\"1.0\"?>\n")));
        self::assertFalse($type->isEmptyValue(new Value('<section><paragraph>a</paragraph></section>')));
    }

    #[DataProvider('provideUnreadableTexts')]
    public function testTextFromOutsideIsRefusedByName(string $text): void
    {
        $type = new Type();

        // A document of invalid input saves as an XML declaration
        foreach ([new Value($text), new Value(new DOMDocument()), new Value("<?xml version=\"1.0\"?>\n")] as $value) {
            self::assertNull($value->getUnreadableText());
            self::assertFalse($type->isEmptyValue($type->acceptValue($value)));
            self::assertSame('', $type->getName($value, new FieldDefinition(), 'eng-GB'));
            $errors = $type->validate(new FieldDefinition(['identifier' => 'body']), $value);
            self::assertCount(1, $errors);
            self::assertStringContainsString('"body"', (string)$errors[0]->getTranslatableMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $type->acceptValue($text);
    }

    public function testRemovedTextInTheEditFormIsEmpty(): void
    {
        $form = $this->createForm(Value::fromStoredText('<section><paragraph>first'));

        $form->submit(['xml' => '']);

        self::assertTrue($form->isSynchronized());
        self::assertNull($form->getData()->getUnreadableText());
        self::assertTrue((new Type())->isEmptyValue($form->getData()));
    }

    #[DataProvider('provideUnreadableTexts')]
    public function testIndexingGoesOn(string $text): void
    {
        $fields = (new SearchField())->getIndexData(
            new Field(['value' => new FieldValue(['data' => $text])]),
            new PersistenceFieldDefinition()
        );

        self::assertCount(2, $fields);
        foreach ($fields as $field) {
            self::assertSame('', trim($field->getValue()));
        }
    }

    private function createForm(Value $value): FormInterface
    {
        $fieldTypeService = $this->createStub(FieldTypeService::class);
        $fieldTypeService->method('getFieldType')->willReturn(new FieldType(new Type()));

        // The edit form of the content sets the value after the field was created
        $form = Forms::createFormFactoryBuilder()
            ->addType(new FormType($fieldTypeService))
            ->getFormFactory()
            ->create(FormType::class, null, ['label' => 'Body']);
        $form->setData($value);

        return $form;
    }
}
