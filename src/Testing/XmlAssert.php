<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Testing;

use DOMDocument;
use DOMElement;
use DOMNameSpaceNode;
use DOMXPath;
use PHPUnit\Framework\Assert;

/**
 * XML assertions for snapshot tests.
 */
final class XmlAssert
{
    /**
     * Element sequence, text, xsi:type and xsi:nil are significant; prefix
     * spelling, attribute sequence and whitespace-only text are ignored.
     */
    public static function assertXmlCanonicallyEquals(string $expected, string $actual, string $message = ''): void
    {
        Assert::assertSame(
            XmlCanonicalizer::canonicalize($expected),
            XmlCanonicalizer::canonicalize($actual),
            $message,
        );
    }

    /** Exact bytes, e.g. for pretty-printed output whose whitespace matters. */
    public static function assertXmlBytesEqual(string $expected, string $actual, string $message = ''): void
    {
        Assert::assertSame($expected, $actual, $message);
    }

    /**
     * @param string|null           $expectedRootPrefix null = unprefixed root element
     * @param array<string, string> $expectedNamespaces prefix => URI declared on the root ('' = default xmlns)
     */
    public static function assertRootPrefixAndNamespaces(
        string $xml,
        ?string $expectedRootPrefix,
        array $expectedNamespaces,
        string $message = '',
    ): void {
        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $doc->loadXML($xml, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        Assert::assertTrue($loaded, $message !== '' ? $message : 'XML is not well-formed');
        $root = $doc->documentElement;
        Assert::assertInstanceOf(DOMElement::class, $root);

        $actualPrefix = $root->prefix === '' ? null : $root->prefix;
        Assert::assertSame($expectedRootPrefix, $actualPrefix, $message !== '' ? $message : 'Root element prefix');

        $declared = [];
        $nodes = (new DOMXPath($doc))->query('namespace::*', $root);
        if ($nodes !== false) {
            foreach ($nodes as $ns) {
                if ($ns instanceof DOMNameSpaceNode && $ns->nodeName !== 'xmlns:xml') {
                    $declared[$ns->prefix] = $ns->namespaceURI;
                }
            }
        }
        foreach ($expectedNamespaces as $prefix => $uri) {
            Assert::assertArrayHasKey($prefix, $declared, $message !== '' ? $message : "Namespace prefix '{$prefix}' not declared on root");
            Assert::assertSame($uri, $declared[$prefix], $message !== '' ? $message : "Namespace URI for prefix '{$prefix}'");
        }
    }
}
