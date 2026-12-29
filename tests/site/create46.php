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
$definition = $types->newFieldDefinitionCreateStruct('body', 'ezxmltext');
$definition->names = ['eng-GB' => 'Body'];
$struct->addFieldDefinition($definition);
$types->publishContentTypeDraft($types->createContentType($struct, [$types->loadContentTypeGroupByIdentifier('Content')]));
$contents = $repository->getContentService();
$create = $contents->newContentCreateStruct($types->loadContentTypeByIdentifier('xml_text_test'), 'eng-GB');
$create->setField('body', '<section><paragraph>Text, <strong>bold</strong></paragraph></section>');
$draft = $contents->createContent($create, [$repository->getLocationService()->newLocationCreateStruct(2)]);
echo 'created ', $contents->publishVersion($draft->getVersionInfo())->id, "\n";
