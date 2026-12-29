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

use eZ\Publish\SPI\FieldType\GatewayBasedStorage;
use eZ\Publish\SPI\FieldType\StorageGateway;
use eZ\Publish\SPI\Persistence\Content\VersionInfo;
use eZ\Publish\SPI\Persistence\Content\Field;
use Psr\Log\LoggerInterface;

class XmlTextStorage extends GatewayBasedStorage
{
    /** @var \Psr\Log\LoggerInterface|null */
    private $logger;

    public function __construct(StorageGateway $gateway, ?LoggerInterface $logger = null)
    {
        parent::__construct($gateway);
        $this->logger = $logger;
    }

    /**
     * A text that cannot be read stays as it is, new versions and copies get it unchanged.
     */
    private function isReadable(Field $field, ?VersionInfo $loadedVersion = null): bool
    {
        if ($field->value->data === null) {
            return true;
        }

        if (StoredText::isBlank($field->value->data)) {
            return false;
        }

        $errors = [];
        if (StoredText::load($field->value->data, $errors) !== null) {
            return true;
        }

        if ($this->logger !== null && $loadedVersion !== null) {
            $this->logger->warning('XmlText document cannot be read', [
                'contentId' => $loadedVersion->contentInfo->id,
                'versionNo' => $loadedVersion->versionNo,
                'languageCode' => $field->languageCode,
                'fieldId' => $field->id,
                'errors' => $errors,
            ]);
        }

        return false;
    }

    /**
     * @see \eZ\Publish\SPI\FieldType\FieldStorage
     */
    public function storeFieldData(VersionInfo $versionInfo, Field $field, array $context)
    {
        if (!$this->isReadable($field)) {
            return;
        }

        $update = $this->gateway->storeFieldData($versionInfo, $field);

        if ($update) {
            return true;
        }
    }

    /**
     * Modifies $field if needed, using external data (like for Urls).
     *
     * @param \eZ\Publish\SPI\Persistence\Content\VersionInfo $versionInfo
     * @param \eZ\Publish\SPI\Persistence\Content\Field $field
     * @param array $context
     */
    public function getFieldData(VersionInfo $versionInfo, Field $field, array $context)
    {
        if ($this->isReadable($field, $versionInfo)) {
            $this->gateway->getFieldData($field);
        }
    }

    public function deleteFieldData(VersionInfo $versionInfo, array $fieldIds, array $context)
    {
        foreach ($fieldIds as $fieldId) {
            $this->gateway->unlinkUrl($fieldId, $versionInfo->versionNo);
        }
    }

    /**
     * Checks if field type has external data to deal with.
     *
     * @return bool
     */
    public function hasFieldData()
    {
        return true;
    }

    public function getIndexData(VersionInfo $versionInfo, Field $field, array $context)
    {
    }
}
