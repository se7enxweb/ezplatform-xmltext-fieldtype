<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
namespace EzSystems\EzPlatformXmlTextFieldTypeBundle\Tests\Resources;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The settings name the stylesheets by the directory Composer installs this package to.
 */
class StylesheetPathTest extends TestCase
{
    #[DataProvider('provideSettingsFiles')]
    public function testStylesheetsAreInThisPackage(string $settingsFile, int $expectedCount): void
    {
        $root = dirname(__DIR__, 3);
        $package = json_decode(file_get_contents($root . '/composer.json'), true)['name'];
        $settings = file_get_contents($root . '/bundle/Resources/config/' . $settingsFile);

        self::assertSame($expectedCount, preg_match_all('#"%kernel\.project_dir%/vendor/([^"]+)"#', $settings, $matches));
        foreach ($matches[1] as $path) {
            self::assertStringStartsWith($package . '/', $path);
            self::assertFileExists($root . substr($path, strlen($package)));
        }
    }

    public static function provideSettingsFiles(): iterable
    {
        yield ['default_settings.yml', 2];
        yield ['fieldtype_services.yml', 1];
    }
}
