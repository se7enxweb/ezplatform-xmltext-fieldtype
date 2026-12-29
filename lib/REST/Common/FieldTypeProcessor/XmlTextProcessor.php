<?php

/**
 * This file is part of the eZ Platform XmlText Field Type package.
 *
 * @copyright Copyright (C) eZ Systems AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 *
 * @version //autogentag//
 */
namespace eZ\Publish\Core\REST\Common\FieldTypeProcessor;

use eZ\Publish\Core\FieldType\XmlText\Type;
use Ibexa\Contracts\Rest\FieldTypeProcessor;

class XmlTextProcessor extends FieldTypeProcessor
{
    /**
     * {@inheritdoc}
     */
    public function preProcessFieldSettingsHash(mixed $incomingSettingsHash): mixed
    {
        if (isset($incomingSettingsHash['tagPreset'])) {
            switch ($incomingSettingsHash['tagPreset']) {
                case 'TAG_PRESET_DEFAULT':
                    $incomingSettingsHash['tagPreset'] = Type::TAG_PRESET_DEFAULT;
                    break;
                case 'TAG_PRESET_SIMPLE_FORMATTING':
                    $incomingSettingsHash['tagPreset'] = Type::TAG_PRESET_SIMPLE_FORMATTING;
            }
        }

        return $incomingSettingsHash;
    }

    /**
     * {@inheritdoc}
     */
    public function postProcessFieldSettingsHash(mixed $outgoingSettingsHash): mixed
    {
        if (isset($outgoingSettingsHash['tagPreset'])) {
            switch ($outgoingSettingsHash['tagPreset']) {
                case Type::TAG_PRESET_DEFAULT:
                    $outgoingSettingsHash['tagPreset'] = 'TAG_PRESET_DEFAULT';
                    break;
                case Type::TAG_PRESET_SIMPLE_FORMATTING:
                    $outgoingSettingsHash['tagPreset'] = 'TAG_PRESET_SIMPLE_FORMATTING';
            }
        }

        return $outgoingSettingsHash;
    }
}
