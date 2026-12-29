<?php

declare(strict_types=1);

use App\Kernel;
use Symfony\Component\Dotenv\Dotenv;

require getcwd() . '/vendor/autoload.php';
(new Dotenv())->bootEnv(getcwd() . '/.env');
$kernel = new Kernel((string)$_SERVER['APP_ENV'], (bool)$_SERVER['APP_DEBUG']);
$kernel->boot();
$repository = $kernel->getContainer()->get('ibexa.api.repository');
$repository->getPermissionResolver()->setCurrentUserReference($repository->getUserService()->loadUserByLogin('admin'));
$types = $repository->getContentTypeService();
$struct = $types->newContentTypeCreateStruct('xml_text_test');
$struct->mainLanguageCode = 'eng-GB';
$struct->names = ['eng-GB' => 'XML text test'];
$struct->nameSchema = '<title>';
$title = $types->newFieldDefinitionCreateStruct('title', 'ezstring');
$title->names = ['eng-GB' => 'Title'];
$title->position = 1;
$struct->addFieldDefinition($title);
$definition = $types->newFieldDefinitionCreateStruct('body', 'ezxmltext');
$definition->names = ['eng-GB' => 'Body'];
$definition->position = 2;
$struct->addFieldDefinition($definition);
$types->publishContentTypeDraft($types->createContentType($struct, [$types->loadContentTypeGroupByIdentifier('Content')]));
$contents = $repository->getContentService();
$create = static function (string $title, string $body) use ($contents, $types, $repository) {
    $struct = $contents->newContentCreateStruct($types->loadContentTypeByIdentifier('xml_text_test'), 'eng-GB');
    $struct->setField('title', $title);
    $struct->setField('body', "<section><paragraph>$body</paragraph></section>");
    $draft = $contents->createContent($struct, [$repository->getLocationService()->newLocationCreateStruct(2)]);

    return $contents->publishVersion($draft->getVersionInfo())->contentInfo;
};
$target = $create('The target', 'Text of the target');
$item = $create(
    'An item',
    sprintf(
        'Text, <strong>bold</strong></paragraph><paragraph><embed view="embed" size="medium" object_id="%d"/></paragraph>'
        . '<paragraph><embed view="embed" size="medium" node_id="%d"/>',
        $target->id,
        $target->mainLocationId
    )
);
file_put_contents('var/item-page', sprintf('/view/content/%d/full/1/%d', $item->id, $item->mainLocationId));
echo 'created ', $target->id, ' and ', $item->id, "\n";
