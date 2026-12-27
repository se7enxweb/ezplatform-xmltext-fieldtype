<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace EzSystems\EzPlatformXmlTextFieldTypeBundle\Tests\Resources;

use DOMDocument;
use EzSystems\EzPlatformXmlTextFieldTypeBundle\DependencyInjection\EzSystemsEzPlatformXmlTextFieldTypeExtension;
use eZ\Publish\Core\FieldType\XmlText\Converter\Html5;
use FilesystemIterator;
use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionNamedType;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Yaml\Yaml;

/**
 * The classes, services and settings of this package use names the current platform has.
 */
final class ServicesTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../';

    #[DataProvider('provideClasses')]
    public function testClassFitsThePlatform(string $class): void
    {
        self::assertTrue(class_exists($class) || interface_exists($class));
        foreach ((new ReflectionClass($class))->getMethods() as $method) {
            if ($method->getDeclaringClass()->getName() !== $class) {
                continue;
            }
            foreach ($method->getParameters() as $parameter) {
                $type = $parameter->getType();
                if ($type instanceof ReflectionNamedType && !$type->isBuiltin() && $type->getName() !== 'self') {
                    self::assertTrue(
                        class_exists($type->getName()) || interface_exists($type->getName()),
                        sprintf('%s::%s() asks for %s', $class, $method->getName(), $type->getName())
                    );
                }
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideClasses(): iterable
    {
        $prefixes = json_decode((string)file_get_contents(self::ROOT . 'composer.json'), true)['autoload']['psr-4'];
        foreach ($prefixes as $prefix => $directory) {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator(self::ROOT . $directory, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($files as $file) {
                if ($file->getExtension() === 'php') {
                    $class = $prefix . strtr(substr($file->getPathname(), strlen(self::ROOT . $directory) + 1, -4), '/', '\\');

                    yield $class => [$class];
                }
            }
        }
    }

    public function testServicesOfThePlatformHaveTheirCurrentNames(): void
    {
        $container = new ContainerBuilder();
        (new EzSystemsEzPlatformXmlTextFieldTypeExtension())->load([], $container);
        $unknown = [];
        foreach ($container->getDefinitions() as $id => $definition) {
            foreach ($definition->getArguments() as $argument) {
                $reference = $argument instanceof Reference ? (string)$argument : '';
                if (str_starts_with($reference, 'ezpublish') && !$container->has($reference)) {
                    $unknown[] = $id . ' uses ' . $reference;
                }
            }
            foreach (array_keys($definition->getTags()) as $tag) {
                if (str_starts_with($tag, 'ezpublish') && $tag !== 'ezpublish.ezxml.converter') {
                    $unknown[] = $id . ' has the tag ' . $tag;
                }
            }
        }

        self::assertSame([], $unknown);
    }

    public function testATextBecomesHtml(): void
    {
        $parameters = Yaml::parseFile(self::ROOT . 'bundle/Resources/config/default_settings.yml')['parameters'];
        $configResolver = $this->createMock(ConfigResolverInterface::class);
        $configResolver->method('getParameter')->willReturnCallback(
            static fn (string $name): array => array_map(
                static fn (array $stylesheet): array => [
                    'path' => str_replace(
                        '%kernel.project_dir%/vendor/se7enxweb/ezplatform-xmltext-fieldtype/',
                        self::ROOT,
                        $stylesheet['path']
                    ),
                ] + $stylesheet,
                $parameters['ibexa.site_access.config.default.' . $name]
            )
        );
        $converter = new Html5(
            self::ROOT . 'lib/FieldType/XmlText/Input/Resources/stylesheets/eZXml2Html5.xsl',
            $configResolver
        );
        $document = new DOMDocument();
        $document->loadXML('<section><header>Title</header><paragraph>A <strong>bold</strong> word</paragraph></section>');

        $html = $converter->convert($document);

        self::assertStringContainsString('Title</h', $html);
        self::assertMatchesRegularExpression('#<p[^>]*>A <(b|strong)>bold</\1> word</p>#', $html);
    }
}
