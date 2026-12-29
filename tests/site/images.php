<?php

/**
 * Resized images of a complete site when the classic kernel removes, trashes and restores content.
 *
 * Runs in the directory of the project; its web server answers at SITE_URL. CLASSIC_EVENTS is "off" if
 * site-legacy-bundle switches the image events of the classic kernel off.
 */
declare(strict_types=1);

use App\Kernel;
use Symfony\Component\Dotenv\Dotenv;

const TYPE = 'image_test';

require getcwd() . '/vendor/autoload.php';
(new Dotenv())->bootEnv(getcwd() . '/.env');
$kernel = new Kernel((string)$_SERVER['APP_ENV'], (bool)$_SERVER['APP_DEBUG']);
$kernel->boot();
$repository = $kernel->getContainer()->get('ibexa.api.repository');
$repository->getPermissionResolver()->setCurrentUserReference($repository->getUserService()->loadUserByLogin('admin'));
$contents = $repository->getContentService();
$types = $repository->getContentTypeService();
$listens = getenv('CLASSIC_EVENTS') !== 'off';
$failures = 0;

$check = static function (bool $condition, string $what) use (&$failures): void {
    $failures += $condition ? 0 : 1;
    echo $condition ? 'ok:   ' : 'FAIL: ', $what, "\n";
};
$onDisk = static function (?string $address): bool {
    clearstatcache();

    return $address !== null && is_file(getcwd() . '/public' . rawurldecode((string)parse_url($address, PHP_URL_PATH)));
};
/** @return array{0: ?string, 1: ?string} addresses of the original and of the resized image in the page */
$getAddresses = static function (int $id) use ($contents): array {
    $info = $contents->loadContentInfo($id);
    $page = (string)file_get_contents(
        getenv('SITE_URL') . sprintf('/view/content/%d/full/1/%d', $id, $info->mainLocationId),
        false,
        stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 300]])
    );
    preg_match('#data-original="([^"]*)"#', $page, $original);
    preg_match('#data-resized="([^"]*)"#', $page, $resized);
    if (!isset($original[1], $resized[1])) {
        echo $http_response_header[0] ?? '', ' ', substr(trim(strip_tags($page)), 0, 600), "\n";
    }
    echo '      original ', $original[1] ?? '-', "\n      resized  ", $resized[1] ?? '-', "\n";

    return [$original[1] ?? null, $resized[1] ?? null];
};
$classic = static function (string $action, int $id): void {
    putenv("IMAGE_TEST_ACTION=$action");
    putenv("IMAGE_TEST_ID=$id");
    passthru('bash -c ' . escapeshellarg(PHP_BINARY . ' bin/console ezpublish:legacy:script image_test.php 2>&1 | grep -v "DEBUG\|^ .* at /"; exit ${PIPESTATUS[0]}'), $code);
    if ($code !== 0) {
        throw new RuntimeException("The classic kernel ends with $code");
    }
};

$struct = $types->newContentTypeCreateStruct(TYPE);
$struct->mainLanguageCode = 'eng-GB';
$struct->names = ['eng-GB' => 'Image test'];
$struct->nameSchema = '<title>';
$position = 0;
foreach (['title' => 'ibexa_string', 'image' => 'ibexa_image'] as $identifier => $fieldType) {
    $definition = $types->newFieldDefinitionCreateStruct($identifier, $fieldType);
    $definition->names = ['eng-GB' => ucfirst($identifier)];
    $definition->position = ++$position;
    $struct->addFieldDefinition($definition);
}
$types->publishContentTypeDraft($types->createContentType($struct, [$types->loadContentTypeGroupByIdentifier('Content')]));

/** Two versions with the same image */
$create = static function (string $title) use ($contents, $types, $repository): int {
    $file = getcwd() . '/var/' . $title . '.png';
    $image = imagecreatetruecolor(800, 600);
    imagefill($image, 0, 0, (int)imagecolorallocate($image, random_int(0, 255), 80, 120));
    imagepng($image, $file);
    $struct = $contents->newContentCreateStruct($types->loadContentTypeByIdentifier(TYPE), 'eng-GB');
    $struct->setField('title', $title);
    $struct->setField('image', $file);
    $draft = $contents->createContent($struct, [$repository->getLocationService()->newLocationCreateStruct(2)]);
    $first = $contents->publishVersion($draft->getVersionInfo());
    $update = $contents->newContentUpdateStruct();
    $update->setField('title', "$title again");
    $second = $contents->createContentDraft($first->contentInfo)->getVersionInfo();
    $contents->updateContent($second, $update);
    $contents->publishVersion($second);

    return $first->id;
};
$goes = static function (?string $resized, string $when) use ($check, $onDisk, $listens): void {
    if ($listens) {
        $check($resized !== null && !$onDisk($resized), "$when: the resized image is deleted");
    } else {
        echo 'note: ', $when, ': the events are switched off, the resized image ', $onDisk($resized) ? 'stays' : 'is gone', "\n";
    }
};

$cases = [
static function () use ($create, $getAddresses, $check, $onDisk, $classic, $goes): void {
    echo "--- one of two versions is removed\n";
    $id = $create('versions');
    [$original, $resized] = $getAddresses($id);
    $check($onDisk($original) && $onDisk($resized), 'both images exist before');
    $classic('remove-version', $id);
    $check($onDisk($original), 'the original stays');
    $check($onDisk($resized), 'the resized image stays, version 2 uses it');
    $check($onDisk($getAddresses($id)[1]), 'the page leads to an existing resized image');
},
static function () use ($create, $getAddresses, $check, $onDisk, $classic, $goes): void {
    echo "--- the item is removed\n";
    $id = $create('removed');
    [$original, $resized] = $getAddresses($id);
    $check($onDisk($original) && $onDisk($resized), 'both images exist before');
    $classic('remove', $id);
    $check($original !== null && !$onDisk($original), 'the original is deleted');
    $goes($resized, 'item removed');
},
static function () use ($create, $getAddresses, $check, $onDisk, $classic, $goes): void {
    echo "--- the item goes to the trash and comes back\n";
    $id = $create('trashed');
    [$original, $resized] = $getAddresses($id);
    $check($onDisk($original) && $onDisk($resized), 'both images exist before');
    $classic('trash', $id);
    $check($original !== null && !$onDisk($original), 'the original has moved');
    $goes($resized, 'item trashed');
    $classic('restore', $id);
    [$original, $resized] = $getAddresses($id);
    $check($onDisk($original), 'the restored original exists');
    $check($onDisk($resized), 'the page of the restored item leads to an existing resized image');
},
];
foreach ($cases as $case) {
    try {
        $case();
    } catch (Throwable $e) {
        echo 'FAIL: ', get_class($e), ': ', $e->getMessage(), "\n", $e->getTraceAsString(), "\n";
        ++$failures;
    }
}
echo $failures === 0 ? "PASS\n" : "$failures failures\n";
exit($failures === 0 ? 0 : 1);
