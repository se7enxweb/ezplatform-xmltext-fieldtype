<?php

/**
 * @copyright Copyright (C) eZ Systems AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
namespace eZ\Publish\Core\FieldType\XmlText\XmlTextStorage\Gateway;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use DOMDocument;
use Ibexa\Core\Base\Exceptions\NotFoundException;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway as LocationGateway;
use Ibexa\Core\Persistence\Legacy\URL\Gateway\DoctrineDatabase as UrlDoctrineDatabase;
use Ibexa\Core\FieldType\Url\UrlStorage\Gateway as UrlGateway;
use eZ\Publish\Core\FieldType\XmlText\XmlTextStorage\Gateway;
use Ibexa\Contracts\Core\Persistence\Content\Field;
use Ibexa\Contracts\Core\Persistence\Content\VersionInfo;

class DoctrineStorage extends Gateway
{
    /**
     * @var \Doctrine\DBAL\Connection
     */
    protected $connection;

    public function __construct(Connection $connection, UrlGateway $urlGateway)
    {
        parent::__construct($urlGateway);

        $this->connection = $connection;
    }

    /**
     * Populates $field->value with external data.
     *
     * @param \eZ\Publish\SPI\Persistence\Content\Field $field
     */
    public function getFieldData(Field $field)
    {
        if ($field->value->data === null) {
            return;
        }

        $doc = new DOMDocument();
        if (!$doc->loadXML($field->value->data)) {
            return;
        }

        $linkTags = $doc->getElementsByTagName('link');

        if ($linkTags->length > 0) {
            $links = [];

            foreach ($linkTags as $link) {
                $urlId = $link->getAttribute('url_id');
                if (!empty($urlId)) {
                    if (!isset($links[$urlId])) {
                        $links[$urlId] = [];
                    }
                    $links[$urlId][] = $link;
                }
            }

            if (!empty($links)) {
                $linkIdUrlMap = $this->getIdUrlMap(array_keys($links));

                foreach ($linkIdUrlMap as $urlId => $url) {
                    foreach ($links[$urlId] as $link) {
                        $link->setAttribute('url', $url);
                        $link->removeAttribute('url_id');
                    }
                }

                // Store xml changes back to field
                $field->value->data = $doc->saveXML();
            }
        }

        if ($this->resolveRemoteIds($doc)) {
            $field->value->data = $doc->saveXML();
        }
    }

    /**
     * Gives elements that refer to content or a location by its remote ID the local ID.
     *
     * Texts from content packages of Exponential can have such references. Exponential looks them up when it shows the
     * text. A reference to something that does not exist is left as it is.
     *
     * @param \DOMDocument $doc
     *
     * @return bool whether an element was changed
     */
    private function resolveRemoteIds(DOMDocument $doc)
    {
        $objects = [];
        $nodes = [];
        foreach (['link', 'embed', 'embed-inline'] as $tagName) {
            foreach ($doc->getElementsByTagName($tagName) as $tag) {
                if ($tag->getAttribute('object_id') !== '' || $tag->getAttribute('node_id') !== '') {
                    continue;
                }
                if ($tag->getAttribute('object_remote_id') !== '') {
                    $objects[$tag->getAttribute('object_remote_id')][] = $tag;
                } elseif ($tag->getAttribute('node_remote_id') !== '') {
                    $nodes[$tag->getAttribute('node_remote_id')][] = $tag;
                }
            }
        }

        $isChanged = false;
        $objectIds = empty($objects) ? [] : $this->getObjectId(array_map('strval', array_keys($objects)));
        foreach ($objectIds as $remoteId => $id) {
            foreach ($objects[$remoteId] ?? [] as $tag) {
                $tag->setAttribute('object_id', $id);
                $tag->removeAttribute('object_remote_id');
                $isChanged = true;
            }
        }
        $nodeIds = empty($nodes) ? [] : $this->getNodeId(array_map('strval', array_keys($nodes)));
        foreach ($nodeIds as $remoteId => $id) {
            foreach ($nodes[$remoteId] ?? [] as $tag) {
                $tag->setAttribute('node_id', $id);
                $tag->removeAttribute('node_remote_id');
                $isChanged = true;
            }
        }

        return $isChanged;
    }

    /**
     * Stores data, external to XMLText type.
     *
     * @param \eZ\Publish\SPI\Persistence\Content\VersionInfo $versionInfo
     * @param \eZ\Publish\SPI\Persistence\Content\Field $field
     *
     * @return bool
     */
    public function storeFieldData(VersionInfo $versionInfo, Field $field)
    {
        if ($field->value->data === null) {
            $this->removeLinks($field->id, $versionInfo->versionNo, []);

            return;
        }

        $doc = new DOMDocument();
        if (!$doc->loadXML($field->value->data)) {
            return;
        }

        // Get all element tag types that contain url's or object_remote_id
        $urls = [];
        $remoteIds = [];
        $elements = [];
        foreach (['link', 'embed', 'embed-inline'] as $tagName) {
            $tags = $doc->getElementsByTagName($tagName);
            if ($tags->length === 0) {
                continue;
            }

            // First loop on $elements to populate $urls & $remoteIds
            /** @var $tag \DOMElement */
            foreach ($tags as $tag) {
                $url = null;
                if ($tag->hasAttribute('url')) {
                    $url = $tag->getAttribute('url');
                } elseif ($tag->hasAttribute('href')) {
                    $url = $tag->getAttribute('href');
                } elseif ($tag->hasAttribute('object_remote_id')) {
                    $remoteIds[$tag->getAttribute('object_remote_id')] = true;
                } else {
                    continue;
                }

                // Keep url unique if it has value
                if ($url) {
                    $urls[$url] = true;
                }

                $elements[] = $tag;
            }
        }
        unset($tags);

        // A version is stored several times while it is edited: links it already has are kept and not added again,
        // links that are no longer in the text are removed below. A link whose URL is unknown still has its id.
        $urlLinkSet = [];
        foreach ($doc->getElementsByTagName('link') as $link) {
            if ($link->hasAttribute('url_id')) {
                $urlLinkSet[] = (int)$link->getAttribute('url_id');
            }
        }

        // If we found some elements, fix them to point to internal ids
        if (!empty($elements)) {
            $linksIds = $this->getUrlIdMap(array_keys($urls));
            $objectRemoteIdMap = $this->getObjectId(array_keys($remoteIds));
            $linkedUrlIds = empty($urls) ? [] : $this->getLinkedUrlIds($field->id, $versionInfo->versionNo);

            // Now loop again to insert the right value in "url_id" attribute and fix "object_remote_id"
            /** @var $element \DOMElement */
            foreach ($elements as $element) {
                if ($element->hasAttribute('url')) {
                    $url = $element->getAttribute('url');
                    if (!$url) {
                        throw new NotFoundException('<link url=', $url);
                    }

                    // Insert url once if not already existing
                    if (!isset($linksIds[$url])) {
                        $linksIds[$url] = $this->insertUrl($url);
                    }
                    if (!\in_array((int)$linksIds[$url], $linkedUrlIds, true)) {
                        $this->linkUrl($linksIds[$url], $field->id, $versionInfo->versionNo);
                        $linkedUrlIds[] = (int)$linksIds[$url];
                    }
                    $urlLinkSet[] = (int)$linksIds[$url];

                    $element->setAttribute('url_id', $linksIds[$url]);
                    $element->removeAttribute('url');
                } elseif ($element->hasAttribute('href')) {
                    $url = $element->getAttribute('href');
                    if (!$url) {
                        throw new NotFoundException('<link href=', $url);
                    }

                    // Insert url once if not already existing
                    if (!isset($linksIds[$url])) {
                        $linksIds[$url] = $this->insertUrl($url);
                    }
                    if (!\in_array((int)$linksIds[$url], $linkedUrlIds, true)) {
                        $this->linkUrl($linksIds[$url], $field->id, $versionInfo->versionNo);
                        $linkedUrlIds[] = (int)$linksIds[$url];
                    }
                    $urlLinkSet[] = (int)$linksIds[$url];

                    $element->setAttribute('url_id', $linksIds[$url]);
                    $element->removeAttribute('href');
                } elseif ($element->hasAttribute('object_remote_id')) {
                    $objectRemoteId = $element->getAttribute('object_remote_id');
                    if (!isset($objectRemoteIdMap[$objectRemoteId])) {
                        // Kept as it is, like the ID of content that does not exist: texts from content packages of
                        // Exponential can have it, and they must stay editable
                        continue;
                    }

                    $element->setAttribute('object_id', $objectRemoteIdMap[$objectRemoteId]);
                    $element->removeAttribute('object_remote_id');
                }
            }

            // Store xml changes back to field
            $field->value->data = $doc->saveXML();
        }

        $this->removeLinks($field->id, $versionInfo->versionNo, array_values(array_unique($urlLinkSet)));

        // Return true if some elements where changed
        return !empty($elements);
    }

    /**
     * Removes the links of the field in the version to all other URLs than the given ones.
     *
     * The URLs themselves are kept: in a database shared with Exponential a field can use a URL it has no link to, so
     * a URL without a link is not known to be unused.
     *
     * @param int|string $fieldId
     * @param int $versionNo
     * @param int[] $keptUrlIds
     */
    protected function removeLinks($fieldId, $versionNo, array $keptUrlIds)
    {
        $q = $this->connection->createQueryBuilder();
        $q->delete(
            UrlDoctrineDatabase::URL_LINK_TABLE
        )->where(
            $q->expr()->eq('contentobject_attribute_id', ':field_id')
        )->andWhere(
            $q->expr()->eq('contentobject_attribute_version', ':version_no')
        )->setParameter(
            'field_id',
            $fieldId,
            ParameterType::INTEGER
        )->setParameter(
            'version_no',
            $versionNo,
            ParameterType::INTEGER
        );
        if (!empty($keptUrlIds)) {
            $q->andWhere(
                $q->expr()->notIn('url_id', ':url_ids')
            )->setParameter('url_ids', $keptUrlIds, ArrayParameterType::INTEGER);
        }

        $q->executeStatement();
    }

    /**
     * Returns the ids of the URLs the field is linked to in the version.
     *
     * @param int|string $fieldId
     * @param int $versionNo
     *
     * @return int[]
     */
    protected function getLinkedUrlIds($fieldId, $versionNo)
    {
        $q = $this->connection->createQueryBuilder();
        $q->select(
            $this->connection->quoteIdentifier('url_id')
        )->from(
            UrlDoctrineDatabase::URL_LINK_TABLE
        )->where(
            $q->expr()->eq('contentobject_attribute_id', ':field_id')
        )->andWhere(
            $q->expr()->eq('contentobject_attribute_version', ':version_no')
        )->setParameter(
            'field_id',
            $fieldId,
            ParameterType::INTEGER
        )->setParameter(
            'version_no',
            $versionNo,
            ParameterType::INTEGER
        );

        return array_map('intval', $q->executeQuery()->fetchFirstColumn());
    }

    /**
     * Fetches rows in ezcontentobject table referenced by remoteIds in $linksRemoteIds array.
     * Returns as hash with remote id as key and corresponding id as value.
     *
     * @param array $linksRemoteIds
     *
     * @return array
     */
    protected function getObjectId(array $linksRemoteIds)
    {
        $objectRemoteIdMap = [];

        if (!empty($linksRemoteIds)) {
            $q = $this->connection->createQueryBuilder();
            $q->select(
                $this->connection->quoteIdentifier('id'),
                $this->connection->quoteIdentifier('remote_id')
            )->from(
                ContentGateway::CONTENT_ITEM_TABLE
            )->where(
                $q->expr()->in('remote_id', ':remote_ids')
            )->setParameter(
                'remote_ids',
                $linksRemoteIds,
                ArrayParameterType::STRING
            );

            $statement = $q->executeQuery();
            foreach ($statement->fetchAllAssociative() as $row) {
                $objectRemoteIdMap[$row['remote_id']] = $row['id'];
            }
        }

        return $objectRemoteIdMap;
    }

    /**
     * Returns the location IDs that belong to the remote IDs, with the remote ID as key.
     *
     * @param string[] $remoteIds
     *
     * @return array
     */
    protected function getNodeId(array $remoteIds)
    {
        $q = $this->connection->createQueryBuilder();
        $q->select(
            $this->connection->quoteIdentifier('node_id'),
            $this->connection->quoteIdentifier('remote_id')
        )->from(
            LocationGateway::CONTENT_TREE_TABLE
        )->where(
            $q->expr()->in('remote_id', ':remote_ids')
        )->setParameter(
            'remote_ids',
            $remoteIds,
            ArrayParameterType::STRING
        );

        $nodeIds = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $nodeIds[$row['remote_id']] = $row['node_id'];
        }

        return $nodeIds;
    }
}
