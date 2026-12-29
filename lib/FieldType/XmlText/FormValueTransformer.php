<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
namespace eZ\Publish\Core\FieldType\XmlText;

use eZ\Publish\API\Repository\Exceptions\InvalidArgumentException;
use eZ\Publish\API\Repository\FieldType;
use Symfony\Component\Form\DataTransformerInterface;
use Symfony\Component\Form\Exception\TransformationFailedException;

/**
 * The form shows the XML of a field. A text that cannot be read is kept as long as nobody changes it.
 */
class FormValueTransformer implements DataTransformerInterface
{
    /** @var \eZ\Publish\API\Repository\FieldType */
    private $fieldType;

    /** @var \eZ\Publish\Core\FieldType\XmlText\Value|null */
    private $unreadableValue;

    public function __construct(FieldType $fieldType)
    {
        $this->fieldType = $fieldType;
    }

    public function transform($value)
    {
        $this->unreadableValue = $value instanceof Value && $value->getUnreadableText() !== null ? $value : null;

        return $value instanceof Value ? $this->fieldType->toHash($value) : null;
    }

    public function reverseTransform($value)
    {
        if ($value === null) {
            return $this->fieldType->getEmptyValue();
        }

        if (
            $this->unreadableValue !== null
            && $this->normalize($value) === $this->normalize($this->fieldType->toHash($this->unreadableValue))
        ) {
            return $this->unreadableValue;
        }

        // The form showed the text, so somebody has removed it
        if (!isset($value['xml']) || $value['xml'] === '') {
            return $this->fieldType->getEmptyValue();
        }

        try {
            return $this->fieldType->fromHash($value);
        } catch (InvalidArgumentException $e) {
            throw new TransformationFailedException($e->getMessage(), 0, $e);
        }
    }

    /**
     * Browsers send other line ends, and the form removes white space around the text.
     */
    private function normalize(array $hash)
    {
        return trim(str_replace(["\r\n", "\r"], "\n", isset($hash['xml']) ? (string)$hash['xml'] : ''));
    }
}
