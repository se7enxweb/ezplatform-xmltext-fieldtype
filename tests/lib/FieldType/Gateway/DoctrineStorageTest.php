<?php

/**
 * This file is part of the eZ Platform XmlText Field Type package.
 *
 * @copyright Copyright (C) eZ Systems AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 *
 * @version //autogentag//
 */
namespace EzSystems\EzPlatformXmlTextFieldType\Tests\FieldType\Gateway;

use Ibexa\Contracts\Core\Repository\Exceptions\NotFoundException;
use eZ\Publish\Core\FieldType\XmlText\XmlTextStorage\Gateway\DoctrineStorage;
use Ibexa\Contracts\Core\Persistence\Content\Field;
use Ibexa\Contracts\Core\Persistence\Content\FieldValue;
use Ibexa\Contracts\Core\Persistence\Content\VersionInfo;
use PHPUnit\Framework\TestCase;

/**
 * Tests the DoctrineStorage
 * Class DoctrineStorageTest.
 */
class DoctrineStorageTest extends TestCase
{
    /**
     * @return \PHPUnit\Framework\MockObject\MockObject|\eZ\Publish\Core\FieldType\XmlText\XmlTextStorage\Gateway\DoctrineStorage
     */
    protected function getPartlyMockedDoctrineStorage(array $testMethods)
    {
        return $this->getMockBuilder(DoctrineStorage::class)
            ->disableOriginalConstructor()
            ->onlyMethods($testMethods)
            ->getMock();
    }

    /**
     * @return array
     */
    public function providerForTestStoreFieldData()
    {
        /*
         * 1. Input XML
         * 2. Use of getLinksId() in form of array( array $arguments, array $return ), empty means no call
         * 3. Use of getObjectId() in form of array( array $arguments, array $return ), empty means no call
         * 4. Use of insertLink() in form of array( $argument, $return ), empty means no call
         * 5. Use of linkUrl() in form of array( $argument, $return ), empty means no call
         * 6. Expected return value
         * 7. Resulting XML
         */
        return [
            // LINK
            [
                '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><paragraph>This is an <link url="/test">object link</link>.</paragraph></section>
',
                [['/test'], ['/test' => 55]],
                [[], []],
                [],
                [55, null],
                true,
                '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><paragraph>This is an <link url_id="55">object link</link>.</paragraph></section>
',
            ],
            [
                '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><paragraph>This is an <link url="/test">object link</link><link url="/test">object link</link>.</paragraph></section>
',
                [['/test'], ['/test' => 55]],
                [[], []],
                [],
                [55, null],
                true,
                '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><paragraph>This is an <link url_id="55">object link</link><link url_id="55">object link</link>.</paragraph></section>
',
            ],
            [
                '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><paragraph>This is an <link object_remote_id="34oi5ne5tj5iojte8oj58otehj5tjheo8">object link</link>.</paragraph></section>
',
                [[], []],
                [['34oi5ne5tj5iojte8oj58otehj5tjheo8'], ['34oi5ne5tj5iojte8oj58otehj5tjheo8' => 55]],
                [],
                [],
                true,
                '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><paragraph>This is an <link object_id="55">object link</link>.</paragraph></section>
',
            ],
            [
                '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><paragraph>This is an <link object_remote_id="34oi5ne5tj5iojte8oj58otehj5tjheo8">object link</link><embed object_remote_id="34oi5ne5tj5iojte8oj58otehj5tjheo8">object link</embed>.</paragraph></section>
',
                [[], []],
                [['34oi5ne5tj5iojte8oj58otehj5tjheo8'], ['34oi5ne5tj5iojte8oj58otehj5tjheo8' => 55]],
                [],
                [],
                true,
                '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><paragraph>This is an <link object_id="55">object link</link><embed object_id="55">object link</embed>.</paragraph></section>
',
            ],
            [
                '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><paragraph>This is an <link url="/newUrl">object link</link>.</paragraph></section>
',
                [['/newUrl'], []],
                [[], []],
                ['/newUrl', 66],
                [66, null],
                true,
                '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><paragraph>This is an <link url_id="66">object link</link>.</paragraph></section>
',
            ],
            [
                '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><paragraph>This is an <link url_id="55">object link</link>.</paragraph></section>
',
                [],
                [],
                [],
                [],
                false,
                '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><paragraph>This is an <link url_id="55">object link</link>.</paragraph></section>
',
            ],

            // EMBED
            [
                '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><paragraph>This is an <embed object_remote_id="34oi5ne5tj5iojte8oj58otehj5tjheo8">object embed</embed>.</paragraph></section>
',
                [[], []],
                [['34oi5ne5tj5iojte8oj58otehj5tjheo8'], ['34oi5ne5tj5iojte8oj58otehj5tjheo8' => 55]],
                [],
                [],
                true,
                '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><paragraph>This is an <embed object_id="55">object embed</embed>.</paragraph></section>
',
            ],
            [
                '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><paragraph>This is an <embed object_id="55">object embed</embed>.</paragraph></section>
',
                [],
                [],
                [],
                [],
                false,
                '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><paragraph>This is an <embed object_id="55">object embed</embed>.</paragraph></section>
',
            ],

            // EMBED-INLINE
            [
                '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><paragraph>This is an <embed-inline object_remote_id="34oi5ne5tj5iojte8oj58otehj5tjheo8">object embed</embed-inline>.</paragraph></section>
',
                [[], []],
                [['34oi5ne5tj5iojte8oj58otehj5tjheo8'], ['34oi5ne5tj5iojte8oj58otehj5tjheo8' => 55]],
                [],
                [],
                true,
                '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><paragraph>This is an <embed-inline object_id="55">object embed</embed-inline>.</paragraph></section>
',
            ],
            [
                '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><paragraph>This is an <embed-inline object_id="55">object embed</embed-inline>.</paragraph></section>
',
                [],
                [],
                [],
                [],
                false,
                '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><paragraph>This is an <embed-inline object_id="55">object embed</embed-inline>.</paragraph></section>
',
            ],
        ];
    }

    /**
     * @dataProvider providerForTestStoreFieldData
     */
    public function testStoreFieldData(
        $inputXML,
        $getLinksIdData,
        $getObjectIdData,
        $insertLinkData,
        $linkUrlData,
        $expectedReturnValue,
        $expectedResultXML
    ) {
        $versionInfo = new VersionInfo();
        $field = new Field(['value' => new FieldValue(['data' => $inputXML])]);
        $doctrineStorage = $this->getPartlyMockedDoctrineStorage(['getUrlIdMap', 'getObjectId', 'insertUrl', 'linkUrl', 'getLinkedUrlIds', 'removeLinks']);

        $doctrineStorage->method('getLinkedUrlIds')->willReturn([]);

        $methodMap = [
            'getUrlIdMap' => $getLinksIdData,
            'getObjectId' => $getObjectIdData,
            'insertUrl' => $insertLinkData,
            'linkUrl' => $linkUrlData,
        ];
        foreach ($methodMap as $method => $data) {
            if (empty($data)) {
                $doctrineStorage->expects($this->never())
                    ->method($method);
            } else {
                $doctrineStorage->expects($this->once())
                    ->method($method)
                    ->with($this->equalTo($data[0]))
                    ->willReturn($data[1]);
            }
        }

        $this->assertEquals($expectedReturnValue, $doctrineStorage->storeFieldData($versionInfo, $field));
        $this->assertEquals($expectedResultXML, $field->value->data);
    }

    /**
     * @return array
     */
    public function providerForTestStoreFieldDataException()
    {
        /*
         * 1. Input XML
         * 2. Use of getLinksId() in form of array( array $arguments, array $return ), empty means no call
         * 3. Use of getObjectId() in form of array( array $arguments, array $return ), empty means no call
         * 4. Use of insertLink() in form of array( $argument, $return ), empty means no call
         * 5. Expected return value
         * 6. Resulting XML
         */
        return [
            // LINK
            [
                '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><paragraph>This is an <link url="">object link</link>.</paragraph></section>
',
                [[], []],
                [[], []],
                [],
            ],
        ];
    }

    /**
     * @dataProvider providerForTestStoreFieldDataException
     */
    public function testStoreFieldDataException(
        $inputXML,
        $getLinksIdData,
        $getObjectIdData,
        $insertLinkData
    ) {
        $this->expectException(NotFoundException::class);

        $versionInfo = new VersionInfo();
        $field = new Field(['value' => new FieldValue(['data' => $inputXML])]);
        $doctrineStorage = $this->getPartlyMockedDoctrineStorage(['getUrlIdMap', 'getObjectId', 'insertUrl', 'getLinkedUrlIds', 'removeLinks']);

        $doctrineStorage->method('getLinkedUrlIds')->willReturn([]);

        $methodMap = [
            'getUrlIdMap' => $getLinksIdData,
            'getObjectId' => $getObjectIdData,
            'insertUrl' => $insertLinkData,
        ];
        foreach ($methodMap as $method => $data) {
            if (empty($data)) {
                $doctrineStorage->expects($this->never())
                    ->method($method);
            } else {
                $doctrineStorage->expects($this->once())
                    ->method($method)
                    ->with($this->equalTo($data[0]))
                    ->willReturn($data[1]);
            }
        }

        $doctrineStorage->storeFieldData($versionInfo, $field);
    }

    /**
     * @return array
     */
    public function providerForTestGetFieldData()
    {
        /*
         * 1. Input XML
         * 2. Use of getLinksUrl() in form of array( array $arguments, array $return ), empty means no call
         * 6. Resulting XML
         */
        return [
            // LINK
            [
                '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><paragraph>This is an <link url_id="55">object link</link>.</paragraph></section>
',
                [[55], [55 => '/test']],
                '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><paragraph>This is an <link url="/test">object link</link>.</paragraph></section>
',
            ],
            [
                '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><paragraph>This is an <link url_id="55">object link</link><link url_id="55">object link</link>.</paragraph></section>
',
                [[55], [55 => '/test']],
                '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><paragraph>This is an <link url="/test">object link</link><link url="/test">object link</link>.</paragraph></section>
',
            ],
            [
                '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><paragraph>This is an <link url_id="">object link</link>.</paragraph></section>
',
                [],
                '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><paragraph>This is an <link url_id="">object link</link>.</paragraph></section>
',
            ],
        ];
    }

    /**
     * @dataProvider providerForTestGetFieldData
     */
    public function testGetFieldData(
        $inputXML,
        $getLinksUrlData,
        $expectedResultXML
    ) {
        $field = new Field(['value' => new FieldValue(['data' => $inputXML])]);
        $doctrineStorage = $this->getPartlyMockedDoctrineStorage(['getIdUrlMap']);

        if (empty($getLinksUrlData)) {
            $doctrineStorage->expects($this->never())
                ->method('getIdUrlMap');
        } else {
            $doctrineStorage->expects($this->once())
                ->method('getIdUrlMap')
                ->with($this->equalTo($getLinksUrlData[0]))
                ->willReturn($getLinksUrlData[1]);
        }

        $doctrineStorage->getFieldData($field);
        $this->assertEquals($expectedResultXML, $field->value->data);
    }

    /**
     * 1. Elements in the stored text
     * 2. Content IDs by remote ID
     * 3. Location IDs by remote ID
     * 4. Elements in the text that is read.
     *
     * @return array
     */
    public function providerForTestGetFieldDataWithRemoteIds()
    {
        return [
            'embed' => ['<embed object_remote_id="a1" view="embed" align="left"/>', ['a1' => 55], null, '<embed view="embed" align="left" object_id="55"/>'],
            'embed-inline' => ['<embed-inline object_remote_id="a1"/>', ['a1' => 55], null, '<embed-inline object_id="55"/>'],
            'embed of a location' => ['<embed node_remote_id="n1"/>', null, ['n1' => 57], '<embed node_id="57"/>'],
            'link to content' => ['<link object_remote_id="a1">text</link>', ['a1' => 55], null, '<link object_id="55">text</link>'],
            'link to a location' => ['<link node_remote_id="n1" target="_blank">text</link>', null, ['n1' => 57], '<link target="_blank" node_id="57">text</link>'],
            'several' => [
                '<embed object_remote_id="a1"/><link object_remote_id="a1">text</link><link node_remote_id="n1">text</link>',
                ['a1' => 55],
                ['n1' => 57],
                '<embed object_id="55"/><link object_id="55">text</link><link node_id="57">text</link>',
            ],
            'remote ID of digits only' => ['<embed object_remote_id="123"/>', ['123' => 55], null, '<embed object_id="55"/>'],
            'unknown content' => ['<embed object_remote_id="a2"/>', [], null, '<embed object_remote_id="a2"/>'],
            'unknown location' => ['<link node_remote_id="n2">text</link>', null, [], '<link node_remote_id="n2">text</link>'],
            'local ID is there' => ['<embed object_id="55" object_remote_id="a1"/>', null, null, '<embed object_id="55" object_remote_id="a1"/>'],
        ];
    }

    /**
     * @dataProvider providerForTestGetFieldDataWithRemoteIds
     */
    public function testGetFieldDataWithRemoteIds($stored, $contentIds, $locationIds, $expected)
    {
        $xml = '<?xml version="1.0" encoding="utf-8"?>' . "\n<section><paragraph>%s</paragraph></section>\n";
        $field = new Field(['value' => new FieldValue(['data' => sprintf($xml, $stored)])]);
        $doctrineStorage = $this->getPartlyMockedDoctrineStorage(['getObjectId', 'getNodeId']);
        $doctrineStorage->expects($contentIds === null ? $this->never() : $this->once())
            ->method('getObjectId')->willReturn($contentIds ?? []);
        $doctrineStorage->expects($locationIds === null ? $this->never() : $this->once())
            ->method('getNodeId')->willReturn($locationIds ?? []);

        $doctrineStorage->getFieldData($field);
        $this->assertSame(sprintf($xml, $expected), $field->value->data);
    }

    /**
     * @dataProvider providerForTestStoreFieldDataWithUnknownRemoteId
     */
    public function testStoreFieldDataWithUnknownRemoteId($element)
    {
        $xml = '<?xml version="1.0" encoding="utf-8"?>' . "\n<section><paragraph>$element</paragraph></section>\n";
        $field = new Field(['value' => new FieldValue(['data' => $xml])]);
        $doctrineStorage = $this->getPartlyMockedDoctrineStorage(['getUrlIdMap', 'getObjectId', 'removeLinks']);
        $doctrineStorage->method('getUrlIdMap')->willReturn([]);
        $doctrineStorage->expects($this->once())->method('getObjectId')->with(['a2'])->willReturn([]);

        $doctrineStorage->storeFieldData(new VersionInfo(), $field);
        $this->assertSame($xml, $field->value->data);
    }

    /**
     * @return array
     */
    public function providerForTestStoreFieldDataWithUnknownRemoteId()
    {
        return [
            ['<link object_remote_id="a2">text</link>'],
            ['<embed object_remote_id="a2"/>'],
            ['<embed-inline object_remote_id="a2"/>'],
        ];
    }
}
