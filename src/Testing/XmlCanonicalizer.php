<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Testing;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use DOMXPath;
use RuntimeException;

/**
 * Prefix-insensitive canonical form of an XML document.
 *
 * Plain C14N keeps prefix spelling, so this walks the tree and writes every
 * element/attribute as {namespace-uri}local-name. Attributes sort by expanded
 * name, xmlns declarations are dropped, whitespace-only text nodes are removed,
 * and the QName value of xsi:type is resolved to {uri}local. Element sequence,
 * text, xsi:type and xsi:nil stay significant.
 */
final class XmlCanonicalizer
{
    private const XSI = 'http://www.w3.org/2001/XMLSchema-instance';

    public static function canonicalize(string $xml): string
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $doc = new DOMDocument();
            $doc->preserveWhiteSpace = true;
            $loaded = $doc->loadXML($xml, LIBXML_NONET);
            if (!$loaded || $doc->documentElement === null) {
                $error = libxml_get_last_error();
                throw new RuntimeException('Malformed XML: ' . ($error === false ? 'unknown error' : trim($error->message)));
            }
            if ($doc->doctype !== null) {
                throw new RuntimeException('DOCTYPE is not allowed');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $xpath = new DOMXPath($doc);
        $blank = $xpath->query('//text()[normalize-space(.) = ""]');
        if ($blank !== false) {
            foreach (iterator_to_array($blank) as $node) {
                if ($node instanceof DOMNode) {
                    $node->parentNode?->removeChild($node);
                }
            }
        }

        return self::element($doc->documentElement);
    }

    private static function element(DOMElement $element): string
    {
        $attributes = [];
        foreach ($element->attributes as $attr) {
            if ($attr->namespaceURI === 'http://www.w3.org/2000/xmlns/') {
                continue;
            }
            $name = '{' . ($attr->namespaceURI ?? '') . '}' . $attr->localName;
            $value = $attr->value;
            if ($attr->namespaceURI === self::XSI && $attr->localName === 'type') {
                $value = self::resolveQName($element, $value);
            }
            $attributes[$name] = $value;
        }
        ksort($attributes, SORT_STRING);

        $qualified = '{' . ($element->namespaceURI ?? '') . '}' . $element->localName;
        $out = '<' . $qualified;
        foreach ($attributes as $name => $value) {
            $out .= ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES | ENT_XML1) . '"';
        }
        $out .= '>';

        foreach ($element->childNodes as $child) {
            $out .= self::node($child);
        }

        return $out . '</' . $qualified . '>';
    }

    private static function node(DOMNode $node): string
    {
        if ($node instanceof DOMElement) {
            return self::element($node);
        }
        if ($node instanceof DOMText) {
            return htmlspecialchars($node->data, ENT_XML1 | ENT_NOQUOTES);
        }

        return '';
    }

    private static function resolveQName(DOMElement $context, string $value): string
    {
        $value = trim($value);
        $colon = strpos($value, ':');
        $prefix = $colon === false ? null : substr($value, 0, $colon);
        $local = $colon === false ? $value : substr($value, $colon + 1);
        $uri = $context->lookupNamespaceURI($prefix);

        return $uri === null ? $value : '{' . $uri . '}' . $local;
    }
}
