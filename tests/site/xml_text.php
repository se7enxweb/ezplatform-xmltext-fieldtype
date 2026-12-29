<?php

/**
 * An XML text field in a complete site: written, edited in the editor, published and shown, converted and shown again.
 *
 *   php xml_text.php create     two items; the second one links to the first one and embeds it
 *   php xml_text.php edit       changes the text in the editor of the administration and publishes it
 *   php xml_text.php show       the page of the second item
 *   php xml_text.php converted  the same page after the conversion to rich text
 *
 * Runs in the directory of the project; its web server answers at SITE_URL.
 *
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

use App\Kernel;
use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Core\Repository\Values\Content\RelationType;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;

const TYPE = 'xml_text_test';
const TARGET = 'xml-text-target';
const ITEM = 'xml-text-item';
const ADDRESS = 'https://example.com/path?a=1&b=2';

require getcwd() . '/vendor/autoload.php';
(new Dotenv())->bootEnv(getcwd() . '/.env');

function check(bool $condition, string $what): void
{
    if (!$condition) {
        throw new RuntimeException($what);
    }
    echo 'ok: ', $what, "\n";
}

function browser(): HttpBrowser
{
    return new HttpBrowser(HttpClient::create(['timeout' => 300]));
}

function getPage(HttpBrowser $browser, string $path): string
{
    $browser->request('GET', getenv('SITE_URL') . $path);
    $status = $browser->getInternalResponse()->getStatusCode();
    $content = $browser->getInternalResponse()->getContent();
    if ($status !== 200) {
        file_put_contents(getcwd() . '/var/failed-page.html', $content);
        preg_match('#<title>(.*?)</title>#s', $content, $title);

        throw new RuntimeException("$path answers $status: " . trim(html_entity_decode($title[1] ?? '')));
    }

    return $content;
}

$kernel = new Kernel((string)$_SERVER['APP_ENV'], (bool)$_SERVER['APP_DEBUG']);
$kernel->boot();
/** @var \Ibexa\Contracts\Core\Repository\Repository $repository */
$repository = $kernel->getContainer()->get('ibexa.api.repository');
$repository->getPermissionResolver()->setCurrentUserReference(
    $repository->getUserService()->loadUserByLogin('admin')
);

function create(Repository $repository): void
{
    $types = $repository->getContentTypeService();
    $struct = $types->newContentTypeCreateStruct(TYPE);
    $struct->mainLanguageCode = 'eng-GB';
    $struct->names = ['eng-GB' => 'XML text test'];
    $struct->nameSchema = $struct->urlAliasSchema = '<title>';
    $position = 0;
    foreach (['title' => 'ibexa_string', 'body' => 'ezxmltext'] as $identifier => $fieldType) {
        $definition = $types->newFieldDefinitionCreateStruct($identifier, $fieldType);
        $definition->position = ++$position;
        $definition->names = ['eng-GB' => ucfirst($identifier)];
        $struct->addFieldDefinition($definition);
    }
    $types->publishContentTypeDraft($types->createContentType($struct, [$types->loadContentTypeGroupByIdentifier('Content')]));
    check($types->loadContentTypeByIdentifier(TYPE)->getFieldDefinition('body')->fieldTypeIdentifier === 'ezxmltext', 'the content type has an XML text field');

    $contents = $repository->getContentService();
    $publish = static function (string $remoteId, string $title, string $xml) use ($repository, $types, $contents): int {
        $struct = $contents->newContentCreateStruct($types->loadContentTypeByIdentifier(TYPE), 'eng-GB');
        $struct->remoteId = $remoteId;
        $struct->setField('title', $title);
        $struct->setField('body', $xml);
        $draft = $contents->createContent($struct, [$repository->getLocationService()->newLocationCreateStruct(2)]);

        return $contents->publishVersion($draft->getVersionInfo())->id;
    };
    $target = $publish(TARGET, 'The target', '<section><paragraph>Text of the target</paragraph></section>');
    $publish(ITEM, 'The item', sprintf(
        '<section><paragraph>First text, <strong>bold</strong>, <link url="%s">an address</link>'
        . ' and <link object_id="%d">another item</link>.</paragraph><paragraph><embed object_id="%d" size="medium"/></paragraph></section>',
        htmlspecialchars(ADDRESS),
        $target,
        $target
    ));

    checkLinks($repository, $target);
}

function checkLinks(Repository $repository, int $target): void
{
    $contents = $repository->getContentService();
    $item = $contents->loadContentByRemoteId(ITEM);
    $xml = $item->getFieldValue('body')->xml->saveXML();
    check((bool)preg_match('/ url_id="[1-9]\d*"/', $xml), 'the stored text refers to the address by its number');
    check(str_contains($xml, ' url="' . htmlspecialchars(ADDRESS) . '"'), 'the address is read again');

    $relations = 0;
    foreach ($contents->loadRelationList($item->getVersionInfo(), 0, 100) as $entry) {
        check($entry->getRelation()->getDestinationContentInfo()->id === $target, 'the relation leads to the target');
        $relations |= $entry->getRelation()->type;
    }
    check(
        $relations === (RelationType::LINK->value | RelationType::EMBED->value),
        'the link and the embed are stored as relations'
    );
}

function edit(Repository $repository): void
{
    $contents = $repository->getContentService();
    $item = $contents->loadContentByRemoteId(ITEM);
    $draft = $contents->createContentDraft($item->contentInfo)->getVersionInfo();

    $browser = browser();
    getPage($browser, '/admin/login');
    $browser->submit($browser->getCrawler()->filter('input[name="_password"]')->closest('form')->form([
        '_username' => 'admin',
        '_password' => 'publish',
    ]));
    getPage($browser, sprintf('/admin/content/edit/draft/%d/%d/eng-GB', $item->id, $draft->versionNo));

    $text = $browser->getCrawler()->filter('textarea[name*="[body]"]');
    check(str_contains($text->text(null, false), 'First text'), 'the editor shows the stored text');
    $form = $browser->getCrawler()->filter('button[name$="[publish]"]')->form();
    $form[$text->attr('name')] = str_replace('First text', 'Changed text', $form[$text->attr('name')]->getValue());
    $browser->submit($form);

    $item = $contents->loadContentByRemoteId(ITEM);
    check($item->getVersionInfo()->versionNo === $draft->versionNo, 'the draft of the editor is published');
    checkLinks($repository, $contents->loadContentInfoByRemoteId(TARGET)->id);
}

function show(Repository $repository, string $fieldType): void
{
    check(
        $repository->getContentTypeService()->loadContentTypeByIdentifier(TYPE)->getFieldDefinition('body')->fieldTypeIdentifier === $fieldType,
        "the field has the type $fieldType"
    );
    $contents = $repository->getContentService();
    $item = $contents->loadContentInfoByRemoteId(ITEM);
    $target = $contents->loadContentInfoByRemoteId(TARGET);
    $page = getPage(browser(), sprintf('/view/content/%d/full/1/%d', $item->id, $item->mainLocationId));
    echo $page, "\n";

    check(str_contains($page, 'Changed text, '), 'the page shows the changed text');
    check((bool)preg_match('#<(b|strong)>bold</\1>#', $page), 'bold text stays bold');
    check(str_contains($page, 'href="' . htmlspecialchars(ADDRESS) . '"'), 'the link has its address');
    $alias = $repository->getURLAliasService()->reverseLookup(
        $repository->getLocationService()->loadLocation($target->mainLocationId)
    )->path;
    check((bool)preg_match('#<a href="[^"]*' . preg_quote($alias, '#') . '"[^>]*>another item</a>#', $page), "the other link leads to $alias");
    check(substr_count($page, '[embedded: The target]') === 1, 'the embedded item is shown once');
}

try {
    match ($argv[1] ?? '') {
        'create' => create($repository),
        'edit' => edit($repository),
        'show' => show($repository, 'ezxmltext'),
        'converted' => show($repository, 'ibexa_richtext'),
    };
} catch (Throwable $e) {
    echo 'FAIL ', $argv[1] ?? '', ': ', get_class($e), ': ', $e->getMessage(), "\n", $e->getTraceAsString(), "\n";
    exit(1);
}
echo 'PASS ', $argv[1], "\n";
