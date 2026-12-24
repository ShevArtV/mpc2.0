<?php

namespace MpcVEServices\Handlers\Support;

/**
 * Очистка SVG: остаются только элементы статичной графики и безопасные атрибуты.
 * Файл разбирается как XML — так же, как его прочтёт браузер.
 */
class SvgCleaner
{
    private const SVG_NS = 'http://www.w3.org/2000/svg';
    private const XLINK_NS = 'http://www.w3.org/1999/xlink';
    private const XML_NS = 'http://www.w3.org/XML/1998/namespace';

    private const ELEMENTS = [
        'svg', 'g', 'defs', 'symbol', 'switch', 'title', 'desc', 'path', 'rect', 'circle', 'ellipse',
        'line', 'polyline', 'polygon', 'text', 'tspan', 'textPath', 'linearGradient', 'radialGradient',
        'stop', 'clipPath', 'mask', 'pattern', 'marker', 'filter', 'feBlend', 'feColorMatrix',
        'feComponentTransfer', 'feComposite', 'feConvolveMatrix', 'feDiffuseLighting',
        'feDisplacementMap', 'feDistantLight', 'feDropShadow', 'feFlood', 'feFuncA', 'feFuncB',
        'feFuncG', 'feFuncR', 'feGaussianBlur', 'feMerge', 'feMergeNode', 'feMorphology', 'feOffset',
        'fePointLight', 'feSpecularLighting', 'feSpotLight', 'feTile', 'feTurbulence',
    ];

    /** Чистый SVG в UTF-8; null — файл не разобран или это не SVG. */
    public static function clean(string $svg): ?string
    {
        if (!class_exists(\DOMDocument::class)) {
            return null;
        }
        // DOCTYPE графических редакторов не нужен, а сущности из него опасны.
        $svg = (string)preg_replace('#<!DOCTYPE\b[^>\[]*(\[.*?\]\s*)?>#is', '', $svg);
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = trim($svg) !== '' && $doc->loadXML($svg, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $root = $loaded ? $doc->documentElement : null;
        if (!$root || $root->localName !== 'svg' || $doc->doctype || !self::isGraphic($root)) {
            return null;
        }
        foreach (iterator_to_array($doc->childNodes) as $node) {
            if ($node !== $root) {
                $doc->removeChild($node); // комментарии и инструкции обработки (<?xml-stylesheet)
            }
        }
        self::cleanElement($root);
        return (string)$doc->saveXML($root);
    }

    private static function cleanElement(\DOMElement $element): void
    {
        foreach (iterator_to_array($element->attributes) as $attribute) {
            if (!self::isSafeAttribute($attribute)) {
                $element->removeAttributeNode($attribute);
            }
        }
        foreach (iterator_to_array($element->childNodes) as $child) {
            if ($child instanceof \DOMElement && self::isGraphic($child)) {
                self::cleanElement($child);
            } elseif (!$child instanceof \DOMText) {
                $element->removeChild($child);
            }
        }
    }

    private static function isGraphic(\DOMElement $element): bool
    {
        return in_array($element->namespaceURI, [null, '', self::SVG_NS], true)
            && in_array($element->localName, self::ELEMENTS, true);
    }

    private static function isSafeAttribute(\DOMAttr $attribute): bool
    {
        if (!in_array($attribute->namespaceURI, [null, '', self::XLINK_NS, self::XML_NS], true)) {
            return false;
        }
        $name = strtolower((string)$attribute->localName);
        if (strpos($name, 'on') === 0 || $name === 'base') {
            return false;
        }
        $value = (string)$attribute->value;
        if ($name === 'href') {
            return strpos(trim($value), '#') === 0;
        }
        // В стилях и заливках допустимы только ссылки на элементы этого же файла.
        return !preg_match('/url\s*\(\s*["\']?\s*(?!["\'#\s])|javascript:|expression\s*\(|@import|\\\\/i', $value);
    }
}
