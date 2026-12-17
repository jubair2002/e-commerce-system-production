<?php

declare(strict_types=1);

namespace App\Domain\Catalog;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Strict HTML allowlist sanitizer for product descriptions.
 * Prevents stored XSS (event handlers, javascript: URIs, script/style/iframe/svg tags).
 */
final class HtmlSanitizer
{
    private const ALLOWED_TAGS = [
        'p', 'br', 'ul', 'ol', 'li', 'strong', 'em', 'b', 'i', 'h2', 'h3', 'h4', 'span', 'a',
    ];

    private const DROP_WITH_CONTENT = [
        'script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'noscript', 'template',
    ];

    public static function sanitize(string $html): string
    {
        $html = trim($html);
        if ($html === '') {
            return '';
        }

        // Plain text without HTML tags: preserve line breaks safely
        if (strip_tags($html) === $html) {
            return nl2br(htmlspecialchars($html, ENT_QUOTES, 'UTF-8'));
        }

        $prevUseErrors = libxml_use_internal_errors(true);
        $doc = new DOMDocument('1.0', 'UTF-8');
        $wrapped = '<!DOCTYPE html><html><body><div id="__jp_root">' . $html . '</div></body></html>';
        $doc->loadHTML('<?xml encoding="utf-8" ?>' . $wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($prevUseErrors);

        $root = $doc->getElementById('__jp_root');
        if (!$root instanceof DOMElement) {
            return htmlspecialchars(strip_tags($html), ENT_QUOTES, 'UTF-8');
        }

        self::cleanChildren($root, $doc);

        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $doc->saveHTML($child);
        }
        return trim($out);
    }

    private static function cleanChildren(DOMNode $parent, DOMDocument $doc): void
    {
        $children = [];
        foreach ($parent->childNodes as $c) {
            $children[] = $c;
        }

        foreach ($children as $node) {
            if ($node->nodeType === XML_COMMENT_NODE) {
                $parent->removeChild($node);
                continue;
            }
            if (!$node instanceof DOMElement) {
                continue;
            }

            $tag = strtolower($node->tagName);

            if (in_array($tag, self::DROP_WITH_CONTENT, true)) {
                $parent->removeChild($node);
                continue;
            }

            // Recurse first so nested tags are cleaned
            self::cleanChildren($node, $doc);

            if (!in_array($tag, self::ALLOWED_TAGS, true)) {
                // Unwrap disallowed tag: keep its cleaned children
                while ($node->firstChild !== null) {
                    $parent->insertBefore($node->firstChild, $node);
                }
                $parent->removeChild($node);
                continue;
            }

            // Strip all attributes except safe allowlist on <a>
            $attrsToRemove = [];
            $safeHref = null;
            $safeTitle = null;
            $isBlank = false;

            foreach ($node->attributes as $attr) {
                $aName = strtolower($attr->name);
                $aVal = trim((string)$attr->value);
                $attrsToRemove[] = $attr->name;

                if ($tag === 'a') {
                    if ($aName === 'href' && self::isSafeHref($aVal)) {
                        $safeHref = $aVal;
                    } elseif ($aName === 'title' && $aVal !== '') {
                        $safeTitle = mb_substr($aVal, 0, 200);
                    } elseif ($aName === 'target' && $aVal === '_blank') {
                        $isBlank = true;
                    }
                }
            }

            foreach ($attrsToRemove as $aName) {
                $node->removeAttribute($aName);
            }

            if ($tag === 'a') {
                if ($safeHref !== null) {
                    $node->setAttribute('href', $safeHref);
                }
                if ($safeTitle !== null) {
                    $node->setAttribute('title', $safeTitle);
                }
                if ($isBlank) {
                    $node->setAttribute('target', '_blank');
                    $node->setAttribute('rel', 'noopener noreferrer');
                }
            }
        }
    }

    private static function isSafeHref(string $href): bool
    {
        if ($href === '') {
            return false;
        }
        // Strip ASCII control chars & whitespace before scheme check (blocks "java\tscript:")
        $normalized = preg_replace('/[\x00-\x20]+/', '', $href) ?? '';
        if ($normalized === '') {
            return false;
        }
        if ($normalized[0] === '/' || $normalized[0] === '#') {
            return !str_starts_with($normalized, '//');
        }
        if (preg_match('/^(https?|mailto):/i', $normalized)) {
            return true;
        }
        return false;
    }
}
