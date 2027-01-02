<?php

/**
 * @copyright Copyright (C) eZ Systems AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
namespace eZ\Publish\Core\FieldType\XmlText\Persistence\Legacy;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Type\Gateway as ContentTypeGateway;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialDatabase;

class ContentModelGateway
{
    /**
     * @var \Doctrine\DBAL\Connection
     */
    private $dbal;

    public function __construct(Connection $dbal)
    {
        $this->dbal = $dbal;
    }

    /**
     * An earlier core cannot use a database with the table names of Exponential.
     */
    public function isDatabaseOfExponential(): bool
    {
        return class_exists(ExponentialDatabase::class) && ExponentialDatabase::isUsedBy($this->dbal);
    }

    public function getContentTypeIds($contentTypeIdentifiers)
    {
        $query = $this->dbal->createQueryBuilder();

        $query->select('c.identifier, c.id')
            ->from(ContentTypeGateway::CONTENT_TYPE_TABLE, 'c')
            ->where(
                $query->expr()->in(
                    'c.identifier',
                    ':contentTypeIdentifiers'
                )
            )
            ->setParameter('contentTypeIdentifiers', $contentTypeIdentifiers, ArrayParameterType::STRING);

        $statement = $query->executeQuery();

        $columns = $statement->fetchAllAssociative();
        $result = [];
        foreach ($columns as $column) {
            $result[$column['identifier']] = $column['id'];
        }

        return $result;
    }

    /**
     * @param string $fieldTypeIdentifier
     * @return int
     */
    public function countContentTypeFieldsByFieldType($fieldTypeIdentifier)
    {
        $query = $this->dbal->createQueryBuilder();
        $query->select('count(a.id)')
            ->from(ContentTypeGateway::FIELD_DEFINITION_TABLE, 'a')
            ->where(
                $query->expr()->eq(
                    'a.data_type_string',
                    ':datatypestring'
                )
            )
            ->setParameter('datatypestring', $fieldTypeIdentifier);
        $statement = $query->executeQuery();

        return (int) $statement->fetchOne();
    }

    public function getFieldDefinitionIdentifier(int $id): string
    {
        $query = $this->dbal->createQueryBuilder();
        $query->select('a.identifier')
            ->from(ContentTypeGateway::FIELD_DEFINITION_TABLE, 'a')
            ->where($query->expr()->eq('a.id', ':id'))
            ->setParameter('id', $id)
            ->setMaxResults(1);

        return (string) $query->executeQuery()->fetchOne();
    }

    /**
     * @param string $fromFieldTypeIdentifier
     * @param string $toFieldTypeIdentifier
     * @return \Doctrine\DBAL\Query\QueryBuilder
     */
    public function getContentTypeFieldTypeUpdateQuery($fromFieldTypeIdentifier, $toFieldTypeIdentifier)
    {
        $updateQuery = $this->dbal->createQueryBuilder();
        $updateQuery->update(ContentTypeGateway::FIELD_DEFINITION_TABLE)
            ->set('data_type_string', ':newdatatypestring')
            // was tagPreset in ezxmltext, unused in RichText
            ->set('data_text2', ':datatext2')
            ->where(
                $updateQuery->expr()->eq(
                    'data_type_string',
                    ':olddatatypestring'
                )
            )
            ->setParameters([
                'olddatatypestring' => $fromFieldTypeIdentifier,
                'newdatatypestring' => $toFieldTypeIdentifier,
                'datatext2' => null,
            ]);

        return $updateQuery;
    }

    /**
     * @param string|array $datatypes One datatype may be provided as string. Multiple datatypes areaccepted as array
     * @param int $contentId
     * @return int
     */
    public function getRowCountOfContentObjectAttributes($datatypes, $contentId)
    {
        if (!\is_array($datatypes)) {
            $datatypes = [$datatypes];
        }

        $query = $this->dbal->createQueryBuilder();
        $query->select('count(a.id)')
            ->from(ContentGateway::CONTENT_FIELD_TABLE, 'a')
            ->where(
                $query->expr()->in(
                    'a.data_type_string',
                    $query->createNamedParameter($datatypes, ArrayParameterType::STRING)
                )
            );

        if ($contentId !== null) {
            $query->andWhere(
                $query->expr()->eq(
                    'a.contentobject_id',
                    ':contentid'
                )
            )
            ->setParameter('contentid', $contentId);
        }

        $statement = $query->executeQuery();

        return (int) $statement->fetchOne();
    }

    /**
     * Get the specified field rows.
     * Note that if $contentId !== null, then $offset and $limit will be ignored.
     *
     * @param string|array $datatypes One datatype may be provided as string. Multiple datatypes are accepted as array
     * @param int $contentId
     * @param int $offset
     * @param int $limit
     * @return \Doctrine\DBAL\Driver\Statement|int
     */
    public function getFieldRows($datatypes, $contentId, $offset, $limit)
    {
        if (!\is_array($datatypes)) {
            $datatypes = [$datatypes];
        }

        $query = $this->dbal->createQueryBuilder();
        $query->select('a.*')
            ->from(ContentGateway::CONTENT_FIELD_TABLE, 'a')
            ->where(
                $query->expr()->in(
                    'a.data_type_string',
                    $query->createNamedParameter($datatypes, ArrayParameterType::STRING)
                )
            )
            ->orderBy('a.id')
            ->addOrderBy('a.version');

        if ($contentId === null) {
            $query->setFirstResult($offset)
                ->setMaxResults($limit);
        } else {
            $query->andWhere(
                $query->expr()->eq(
                    'a.contentobject_id',
                    ':contentid'
                )
            )
            ->setParameter('contentid', $contentId);
        }

        return $query->executeQuery();
    }

    /**
     * The position of the last field in the next batch, or null when there are no more fields.
     *
     * A position is the id and the version of a field: versions of a content item share the ids of their fields.
     *
     * @return int[]|null
     */
    public function getEndOfBatch(string $datatype, int $afterId, int $afterVersion, int $size): ?array
    {
        $rows = $this->createFieldsAfterQuery($datatype, $afterId, $afterVersion)
            ->select('a.id, a.version')
            ->setMaxResults($size)
            ->executeQuery()
            ->fetchAllNumeric();

        return $rows === [] ? null : array_map('intval', end($rows));
    }

    /**
     * The fields after the first position, up to and including the second one.
     */
    public function getFieldRowsBetween(
        string $datatype,
        int $afterId,
        int $afterVersion,
        int $lastId,
        int $lastVersion
    ): array {
        return $this->createFieldsAfterQuery($datatype, $afterId, $afterVersion)
            ->select('a.*')
            ->andWhere('a.id < :lastId OR (a.id = :lastId AND a.version <= :lastVersion)')
            ->setParameter('lastId', $lastId, ParameterType::INTEGER)
            ->setParameter('lastVersion', $lastVersion, ParameterType::INTEGER)
            ->executeQuery()
            ->fetchAllAssociative();
    }

    private function createFieldsAfterQuery(string $datatype, int $afterId, int $afterVersion): QueryBuilder
    {
        return $this->dbal->createQueryBuilder()
            ->from(ContentGateway::CONTENT_FIELD_TABLE, 'a')
            ->where('a.data_type_string = :datatype')
            ->andWhere('a.id > :afterId OR (a.id = :afterId AND a.version > :afterVersion)')
            ->setParameter('datatype', $datatype)
            ->setParameter('afterId', $afterId, ParameterType::INTEGER)
            ->setParameter('afterVersion', $afterVersion, ParameterType::INTEGER)
            ->orderBy('a.id')
            ->addOrderBy('a.version');
    }

    /**
     * @param int $id
     * @param int $version
     * @param string $datatext
     * @param string $datatype
     * @return \Doctrine\DBAL\Query\QueryBuilder
     */
    public function getUpdateFieldRowQuery($id, $version, $datatext, $datatype = 'ibexa_richtext')
    {
        $updateQuery = $this->dbal->createQueryBuilder();
        $updateQuery->update(ContentGateway::CONTENT_FIELD_TABLE)
            ->set('data_type_string', ':datatypestring')
            ->set('data_text', ':datatext')
            ->where(
                $updateQuery->expr()->eq(
                    'id',
                    ':id'
                )
            )
            ->andWhere(
                $updateQuery->expr()->eq(
                    'version',
                    ':version'
                )
            )
            ->setParameters([
                'datatypestring' => $datatype,
                'datatext' => $datatext,
                'id' => $id,
                'version' => $version,
            ]);

        return $updateQuery;
    }

    public function contentObjectAttributeExists($objectId, $attributeId, $version, $language)
    {
        $query = $this->dbal->createQueryBuilder();
        $query->select('count(a.id)')
            ->from(ContentGateway::CONTENT_FIELD_TABLE, 'a')
            ->where(
                $query->expr()->eq(
                    'a.data_type_string',
                    ':datatypestring'
                )
            )
            ->andWhere(
                $query->expr()->eq(
                    'a.contentobject_id',
                    ':objectid'
                )
            )
            ->andWhere(
                $query->expr()->eq(
                    'a.id',
                    ':attributeid'
                )
            )
            ->andWhere(
                $query->expr()->eq(
                    'a.version',
                    ':version'
                )
            )
            ->andWhere(
                $query->expr()->eq(
                    'a.language_code',
                    ':language'
                )
            )
            ->setParameter('datatypestring', 'ezxmltext')
            ->setParameter('objectid', $objectId)
            ->setParameter('attributeid', $attributeId)
            ->setParameter('version', $version)
            ->setParameter('language', $language);

        $statement = $query->executeQuery();
        $count = (int)$statement->fetchOne();

        return $count === 1;
    }

    public function updateContentObjectAttribute($xml, $objectId, $attributeId, $version, $language)
    {
        $updateQuery = $this->dbal->createQueryBuilder();
        $updateQuery->update(ContentGateway::CONTENT_FIELD_TABLE)
            ->set('data_text', ':newxml')
            ->where(
                $updateQuery->expr()->eq(
                    'data_type_string',
                    ':datatypestring'
                )
            )
            ->andWhere(
                $updateQuery->expr()->eq(
                    'contentobject_id',
                    ':objectid'
                )
            )
            ->andWhere(
                $updateQuery->expr()->eq(
                    'id',
                    ':attributeid'
                )
            )
            ->andWhere(
                $updateQuery->expr()->eq(
                    'version',
                    ':version'
                )
            )
            ->andWhere(
                $updateQuery->expr()->eq(
                    'language_code',
                    ':language'
                )
            )
            ->setParameter('newxml', $xml)
            ->setParameter('datatypestring', 'ezxmltext')
            ->setParameter('objectid', $objectId)
            ->setParameter('attributeid', $attributeId)
            ->setParameter('version', $version)
            ->setParameter('language', $language);
        $updateQuery->executeStatement();
    }
}
