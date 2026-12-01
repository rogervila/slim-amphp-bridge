<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Testing;

use Rogervila\SlimAmphpBridge\Testing\XmlAssert;
use Rogervila\SlimAmphpBridge\Testing\XmlCanonicalizer;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class XmlAssertTest extends TestCase
{
    private const BASE = '<a:r xmlns:a="urn:x" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">'
        . '<a:one xsi:type="xsd:string" id="1" k="2">x</a:one><a:two>y</a:two></a:r>';

    public function testEqualDespitePrefixAttributeOrderAndWhitespace(): void
    {
        $other = "<b:r xmlns:b=\"urn:x\" xmlns:i=\"http://www.w3.org/2001/XMLSchema-instance\" xmlns:s=\"http://www.w3.org/2001/XMLSchema\">\n"
            . "  <b:one k=\"2\" id=\"1\" i:type=\"s:string\">x</b:one>\n  <b:two>y</b:two>\n</b:r>";

        XmlAssert::assertXmlCanonicallyEquals(self::BASE, $other);
        $this->addToAssertionCount(1);
    }

    public function testElementOrderDiffers(): void
    {
        $this->assertFails(fn () => XmlAssert::assertXmlCanonicallyEquals(
            '<r><a/><b/></r>',
            '<r><b/><a/></r>',
        ));
    }

    public function testTextDiffers(): void
    {
        $this->assertFails(fn () => XmlAssert::assertXmlCanonicallyEquals('<r>a</r>', '<r>b</r>'));
    }

    public function testXsiTypeDiffers(): void
    {
        $xsi = 'xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema"';
        $this->assertFails(fn () => XmlAssert::assertXmlCanonicallyEquals(
            "<r {$xsi}><v xsi:type=\"xsd:int\">1</v></r>",
            "<r {$xsi}><v xsi:type=\"xsd:string\">1</v></r>",
        ));
    }

    public function testMalformedXmlThrows(): void
    {
        $this->expectException(RuntimeException::class);
        XmlCanonicalizer::canonicalize('<r><a></r>');
    }

    public function testDoctypeRejected(): void
    {
        $this->expectException(RuntimeException::class);
        XmlCanonicalizer::canonicalize('<!DOCTYPE r [<!ENTITY e "x">]><r>&e;</r>');
    }

    public function testBytesEqual(): void
    {
        XmlAssert::assertXmlBytesEqual('<a/>', '<a/>');
        $this->assertFails(fn () => XmlAssert::assertXmlBytesEqual('<a/>', "<a/>\n"));
    }

    public function testRootPrefixAndNamespaces(): void
    {
        $xml = '<doc:Wrapper xmlns:doc="urn:example:document"><doc:Content><r xmlns="urn:x">1</r></doc:Content></doc:Wrapper>';
        XmlAssert::assertRootPrefixAndNamespaces($xml, 'doc', ['doc' => 'urn:example:document']);

        $this->assertFails(fn () => XmlAssert::assertRootPrefixAndNamespaces($xml, 'env', []));
        $this->assertFails(fn () => XmlAssert::assertRootPrefixAndNamespaces($xml, null, []));
        $this->assertFails(fn () => XmlAssert::assertRootPrefixAndNamespaces($xml, 'doc', ['doc' => 'urn:wrong']));

        $body = '<r xmlns="urn:x"><c/></r>';
        XmlAssert::assertRootPrefixAndNamespaces($body, null, ['' => 'urn:x']);
    }

    /**
     * @param callable(): void $assertion
     */
    private function assertFails(callable $assertion): void
    {
        try {
            $assertion();
        } catch (AssertionFailedError) {
            $this->addToAssertionCount(1);

            return;
        }
        self::fail('Expected assertion to fail');
    }
}
