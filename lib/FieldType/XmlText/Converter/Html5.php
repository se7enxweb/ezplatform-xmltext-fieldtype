<?php

/**
 * This file is part of the eZ Platform XmlText Field Type package.
 *
 * @copyright Copyright (C) eZ Systems AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 *
 * @version //autogentag//
 */
namespace eZ\Publish\Core\FieldType\XmlText\Converter;

use DOMDocument;
use eZ\Publish\Core\Base\Exceptions\InvalidArgumentType;
use eZ\Publish\Core\FieldType\XmlText\Converter;
use eZ\Publish\Core\MVC\ConfigResolverInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;
use XSLTProcessor;

/**
 * Converts internal XmlText representation to HTML5.
 */
class Html5 implements Converter
{
    /**
     * Path to stylesheet to use.
     *
     * @var string
     */
    protected $stylesheet;

    /**
     * @var \eZ\Publish\Core\MVC\ConfigResolverInterface
     */
    protected $configResolver;

    /**
     * Array of XSL stylesheets to add to the main one, grouped by priority.
     *
     * @var array
     */
    protected $customStylesheets = [];

    /**
     * @var \XSLTProcessor
     */
    protected $xsltProcessor;

    /**
     * Array of converters that needs to be called before actual processing.
     *
     * @var \eZ\Publish\Core\FieldType\XmlText\Converter[]
     */
    private $preConverters;

    /**
     * @var \Psr\Log\LoggerInterface|null
     */
    private $logger;

    /**
     * Ids of the field whose text is converted.
     *
     * @var array
     */
    private $place = [];

    /**
     * Constructor.
     *
     * @param string $stylesheet Stylesheet to use for conversion
     * @param \eZ\Publish\Core\MVC\ConfigResolverInterface $configResolver
     * @param array $customStylesheets Array of XSL stylesheets. Each entry consists in a hash having "path" and "priority" keys.
     * @param \eZ\Publish\Core\FieldType\XmlText\Converter[] $preConverters Array of pre-converters
     *
     * @throws \eZ\Publish\Core\Base\Exceptions\InvalidArgumentType
     */
    public function __construct($stylesheet, ConfigResolverInterface $configResolver, array $customStylesheets = [], array $preConverters = [])
    {
        $this->stylesheet = $stylesheet;
        $this->configResolver = $configResolver;
        $this->setCustomStylesheets($customStylesheets);

        foreach ($preConverters as $preConverter) {
            if (!$preConverter instanceof Converter) {
                throw new InvalidArgumentType('$preConverters', 'eZ\\Publish\\Core\\FieldType\\XmlText\\Converter[]', $preConverter);
            }
        }

        $this->preConverters = $preConverters;
    }

    public function setLogger(LoggerInterface $logger)
    {
        $this->logger = $logger;
    }

    /**
     * Sets the custom stylesheets grouped by priority.
     *
     * @param array $customStylesheets Array of XSL stylesheets. Each entry
     * consists in a hash having "path" and "priority" keys.
     */
    public function setCustomStylesheets($customStylesheets)
    {
        $this->customStylesheets = [];
        if (!$customStylesheets) {
            return;
        }
        foreach ($customStylesheets as $stylesheet) {
            if (!isset($this->customStylesheets[$stylesheet['priority']])) {
                $this->customStylesheets[$stylesheet['priority']] = [];
            }

            $this->customStylesheets[$stylesheet['priority']][] = $stylesheet['path'];
        }
    }

    /**
     * Adds a pre-converter to the list.
     * Use a pre-converter when you need some processing before XSLT transformation (e.g. for custom tags).
     *
     * @param Converter $preConverter
     */
    public function addPreConverter(Converter $preConverter)
    {
        $this->preConverters[] = $preConverter;
    }

    /**
     * @return array|\eZ\Publish\Core\FieldType\XmlText\Converter[]
     */
    public function getPreConverters()
    {
        return $this->preConverters;
    }

    /**
     * Returns the XSLTProcessor to use to transform internal XML to HTML5.
     *
     * @return \XSLTProcessor
     */
    protected function getXSLTProcessor()
    {
        if (isset($this->xsltProcessor)) {
            return $this->xsltProcessor;
        }

        $this->setCustomStylesheets($this->configResolver->getParameter('fieldtypes.ezxml.custom_xsl'));
        $previous = libxml_use_internal_errors(true);
        try {
            $this->xsltProcessor = $this->createProcessor();
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $this->xsltProcessor;
    }

    /**
     * The stylesheets of this package have to be there. One that a project added is left out if it cannot be used.
     *
     * @throws \RuntimeException If a stylesheet of this package cannot be read
     */
    private function createProcessor(): XSLTProcessor
    {
        $ownFiles = \dirname(__DIR__, 4) . '/';
        $stylesheets = [];
        $added = [];
        foreach ($this->getSortedCustomStylesheets() as $stylesheet) {
            $isOwn = strpos((string)$stylesheet, $ownFiles) === 0;
            if (is_file($stylesheet) && (new DOMDocument())->load($stylesheet)) {
                $stylesheets[] = $stylesheet;
                if (!$isOwn) {
                    $added[] = $stylesheet;
                }
            } elseif ($isOwn) {
                throw new RuntimeException("Cannot find XSL stylesheet for XMLText rendering: $stylesheet");
            } else {
                $this->reportLeftOut($stylesheet);
            }
        }

        $processor = $this->import($stylesheets);
        if ($processor !== null) {
            return $processor;
        }

        // One of them is no valid stylesheet: look for it
        $usable = array_values(array_diff($stylesheets, $added));
        $processor = $this->import($usable);
        if ($processor === null) {
            throw new RuntimeException("Cannot read XSL stylesheets for XMLText rendering: {$this->stylesheet}");
        }
        foreach ($added as $stylesheet) {
            // the order of all stylesheets stays the same
            $next = array_values(array_intersect($stylesheets, array_merge($usable, [$stylesheet])));
            $nextProcessor = $this->import($next);
            if ($nextProcessor === null) {
                $this->reportLeftOut($stylesheet);
            } else {
                $usable = $next;
                $processor = $nextProcessor;
            }
        }

        return $processor;
    }

    /**
     * @param string[] $stylesheets
     */
    private function import(array $stylesheets): ?XSLTProcessor
    {
        $xslDoc = new DOMDocument();
        if (!is_file($this->stylesheet) || !$xslDoc->load($this->stylesheet)) {
            throw new RuntimeException("Cannot find XSL stylesheet for XMLText rendering: {$this->stylesheet}");
        }

        // Now loading custom xsl stylesheets dynamically.
        // According to XSL spec, each <xsl:import> tag MUST be loaded BEFORE any other element.
        $insertBeforeEl = $xslDoc->documentElement->firstChild;
        foreach ($stylesheets as $stylesheet) {
            $newEl = $xslDoc->createElement('xsl:import');
            $newEl->setAttribute('href', str_replace('\\', '/', $stylesheet));
            $xslDoc->documentElement->insertBefore($newEl, $insertBeforeEl);
        }
        // Now reload XSL DOM to "refresh" it.
        $xslDoc->loadXML($xslDoc->saveXML());

        $processor = new XSLTProcessor();
        if (!$processor->importStylesheet($xslDoc)) {
            return null;
        }
        $processor->registerPHPFunctions();

        return $processor;
    }

    private function reportLeftOut(string $stylesheet): void
    {
        if ($this->logger !== null) {
            $this->logger->error(
                'A stylesheet of the setting fieldtypes.ezxml.custom_tags is missing or cannot be used. XML texts are shown without it: {path}',
                ['path' => $stylesheet]
            );
        }
    }

    /**
     * Returns custom stylesheets to load, sorted.
     * The order is from the lowest priority to the highest since in case of a conflict,
     * the last loaded XSL template always wins.
     *
     * @return array
     */
    private function getSortedCustomStylesheets()
    {
        $sortedStylesheets = [];
        ksort($this->customStylesheets);
        foreach ($this->customStylesheets as $stylesheets) {
            $sortedStylesheets = array_merge($sortedStylesheets, $stylesheets);
        }

        return $sortedStylesheets;
    }

    /**
     * Convert $xmlDoc from internal representation DOMDocument to HTML5.
     *
     * @param \DOMDocument $xmlDoc
     *
     * @return string
     */
    public function convert(DOMDocument $xmlDoc)
    {
        foreach ($this->getPreConverters() as $preConverter) {
            $preConverter->convert($xmlDoc);
        }

        // An empty text has nothing to show
        if ($xmlDoc->documentElement === null) {
            return '';
        }

        $xsl = $this->getXSLTProcessor();
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reason = null;
        try {
            $html = $xsl->transformToXML($xmlDoc);
            $error = libxml_get_last_error();
            if ($error !== false) {
                $reason = 'XSLT error ' . $error->code;
            }
        } catch (Throwable $e) {
            $html = false;
            $reason = \get_class($e) . ' in ' . basename($e->getFile()) . ', line ' . $e->getLine();
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        // null: the text has no content
        if ($html !== false) {
            if ($reason !== null) {
                $this->report('warning', 'The stylesheets reported an error while they converted an XML text: {reason}', $reason);
            }

            return (string)$html;
        }

        $this->report(
            'error',
            'An XML text cannot be shown completely and is shown in a simple form: {reason}',
            $reason ?? 'the stylesheets returned nothing'
        );

        return (new SimpleHtml())->convert($xmlDoc);
    }

    /**
     * Converts the text of a field. The log names the place if the text cannot be shown completely.
     *
     * @param array $place Any of the ids "content", "version" and "field"
     */
    public function convertField(DOMDocument $xmlDoc, array $place): string
    {
        // an embedded content item can have a text of its own
        $outerPlace = $this->place;
        $this->place = $place;
        try {
            return (string)$this->convert($xmlDoc);
        } finally {
            $this->place = $outerPlace;
        }
    }

    /**
     * The reason does not repeat a message, because a message can contain parts of the text.
     */
    private function report(string $level, string $message, string $reason): void
    {
        if ($this->logger !== null) {
            $this->logger->$level(
                $message,
                ['reason' => $reason] + array_intersect_key($this->place, ['content' => 1, 'version' => 1, 'field' => 1])
            );
        }
    }
}
