<?php

/**
 * @file plugins/generic/crossref/classes/HtmlConverter.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under The MIT License. For full terms see the file LICENSE.
 *
 * @class HtmlConverter
 *
 * @ingroup plugins_generic_crossref
 *
 * @brief Convert stored HTML into the XML markup a target format allows: inline formatting only, or paragraphs and lists too.
 *
 * The HTML is first reduced to allowed_html, as on the website. It is then read into blocks (paragraphs, and lists of
 * items holding blocks), each paragraph a sequence of text segments with the formatting they are in. Whitespace is collapsed,
 * non-breaking spaces included, paragraphs are trimmed, and empty paragraphs, items and lists are dropped.
 * Tags without a formatting or block meaning are dropped and their text kept.
 */

namespace APP\plugins\generic\crossref\classes;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use PKP\core\PKPString;

class HtmlConverter
{
    private const FORMATS = ['i' => 'italic', 'em' => 'emphasis', 'b' => 'bold', 'strong' => 'strong', 'u' => 'underline', 'sup' => 'sup', 'sub' => 'sub'];

    /** Formatting used when a target has no element of its own for it */
    private const FALLBACKS = ['emphasis' => 'italic', 'strong' => 'bold'];

    /** HTML elements that end the paragraph before them and start a new one after them */
    private const BLOCKS = ['p', 'div', 'li', 'dl', 'dt', 'dd', 'blockquote', 'pre', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'table', 'tr', 'td', 'th'];

    /**
     * @param string $namespace Namespace of the created elements
     * @param array<string,string> $elementNames Qualified element names for the formatting ('italic', 'bold', 'underline', 'sup', 'sub',
     *  optionally 'emphasis' and 'strong', else italic and bold are used) and, for block content, for 'paragraph', 'list' and 'list-item'
     */
    public function __construct(private string $namespace, private array $elementNames)
    {
    }

    /**
     * Append HTML as inline content: paragraphs and other blocks are separated by a space, list items by "; ".
     */
    public function appendInline(DOMDocument $doc, DOMNode $parent, string $html): void
    {
        $this->appendSegments($doc, $parent, $this->toInlineSegments($this->parse($html)));
    }

    /**
     * Append HTML as paragraphs, with each list in a paragraph of its own.
     */
    public function appendBlocks(DOMDocument $doc, DOMNode $parent, string $html): void
    {
        $this->appendBlockNodes($doc, $parent, $this->parse($html), false);
    }

    /**
     * Read HTML into blocks. A paragraph is a list of text segments, each with the formatting it is in, outermost first.
     * A list holds items, each again a list of blocks.
     *
     * @return array E.g. for '<p>a <b>b</b></p><ol><li>c</li></ol>':
     *  [
     *      ['segments' => [['text' => 'a ', 'formats' => []], ['text' => 'b', 'formats' => ['bold']]]],
     *      ['items' => [[['segments' => [['text' => 'c', 'formats' => []]]]]], 'ordered' => true],
     *  ]
     */
    private function parse(string $html): array
    {
        if ($html === '') {
            return [];
        }
        $source = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $source->loadHTML('<?xml encoding="UTF-8"><body>' . PKPString::stripUnsafeHtml($html) . '</body>', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $body = $source->getElementsByTagName('body')->item(0);
        return $body ? $this->parseNodes($body->childNodes, []) : [];
    }

    /**
     * Read nodes into blocks, with whitespace collapsed, paragraphs trimmed and empty paragraphs dropped.
     *
     * @param string[] $formats Formatting the nodes are in, outermost first
     */
    private function parseNodes(iterable $nodes, array $formats): array
    {
        $blocks = [['segments' => []]];
        $this->collect($nodes, $formats, $blocks);
        return array_values(array_filter(array_map(fn (array $block) => isset($block['segments']) ? $this->normalizeParagraph($block) : $block, $blocks)));
    }

    /**
     * Add the nodes' text to the last paragraph of $blocks, starting a new paragraph at each block element and line break.
     */
    private function collect(iterable $nodes, array $formats, array &$blocks): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof DOMText) {
                $blocks[array_key_last($blocks)]['segments'][] = ['text' => $node->nodeValue, 'formats' => $formats];
            } elseif ($node instanceof DOMElement) {
                $name = strtolower($node->nodeName);
                if ($name === 'br') {
                    $blocks[] = ['segments' => []];
                } elseif (in_array($name, ['ul', 'ol'])) {
                    $items = [];
                    foreach ($node->childNodes as $child) {
                        // Content outside a <li>, e.g. a nested list an editor left there, becomes an item of its own
                        $isItem = $child instanceof DOMElement && strtolower($child->nodeName) === 'li';
                        if ($item = $this->parseNodes($isItem ? $child->childNodes : [$child], $formats)) {
                            $items[] = $item;
                        }
                    }
                    if ($items) {
                        $blocks[] = ['items' => $items, 'ordered' => $name === 'ol'];
                    }
                    $blocks[] = ['segments' => []];
                } elseif (in_array($name, self::BLOCKS)) {
                    $blocks[] = ['segments' => []];
                    $this->collect($node->childNodes, $formats, $blocks);
                    $blocks[] = ['segments' => []];
                } else {
                    $this->collect($node->childNodes, isset(self::FORMATS[$name]) ? [...$formats, self::FORMATS[$name]] : $formats, $blocks);
                }
            }
        }
    }

    /**
     * Collapse whitespace into one space, also across segments, and trim the paragraph; null if no text is left.
     */
    private function normalizeParagraph(array $paragraph): ?array
    {
        $segments = [];
        $afterSpace = true;
        foreach ($paragraph['segments'] as $segment) {
            $text = preg_replace('/[ \t\n\r\f\v\x{00A0}]+/u', ' ', $segment['text']);
            if ($afterSpace && str_starts_with($text, ' ')) {
                $text = substr($text, 1);
            }
            if ($text !== '') {
                $segments[] = ['text' => $text, 'formats' => $segment['formats']];
                $afterSpace = str_ends_with($text, ' ');
            }
        }
        if ($segments && ($segments[array_key_last($segments)]['text'] = rtrim($segments[array_key_last($segments)]['text'], ' ')) === '') {
            array_pop($segments);
        }
        return $segments ? ['segments' => $segments] : null;
    }

    /**
     * Join blocks into one sequence of text segments: blocks separated by a space, list items by "; ".
     */
    private function toInlineSegments(array $blocks): array
    {
        $segments = [];
        foreach ($blocks as $i => $block) {
            if ($i > 0) {
                $segments[] = ['text' => ' ', 'formats' => []];
            }
            if (isset($block['segments'])) {
                array_push($segments, ...$block['segments']);
                continue;
            }
            foreach ($block['items'] as $j => $item) {
                if ($j > 0) {
                    $segments[] = ['text' => '; ', 'formats' => []];
                }
                array_push($segments, ...$this->toInlineSegments($item));
            }
        }
        return $segments;
    }

    /**
     * Append blocks as paragraph and list elements.
     *
     * @param bool $listsStandAlone Whether a list may stand by itself, as in a list item; elsewhere it is put in a paragraph
     */
    private function appendBlockNodes(DOMDocument $doc, DOMNode $parent, array $blocks, bool $listsStandAlone): void
    {
        foreach ($blocks as $block) {
            if (isset($block['segments'])) {
                $this->appendSegments($doc, $parent->appendChild($this->createElement($doc, 'paragraph')), $block['segments']);
                continue;
            }
            $list = $this->createElement($doc, 'list');
            $list->setAttribute('list-type', $block['ordered'] ? 'order' : 'bullet');
            foreach ($block['items'] as $item) {
                $this->appendBlockNodes($doc, $list->appendChild($this->createElement($doc, 'list-item')), $item, true);
            }
            ($listsStandAlone ? $parent : $parent->appendChild($this->createElement($doc, 'paragraph')))->appendChild($list);
        }
    }

    /**
     * Append text segments, reusing the formatting elements a segment shares with the one before it.
     */
    private function appendSegments(DOMDocument $doc, DOMNode $parent, array $segments): void
    {
        if ($segments) {
            // With formatOutput, libxml puts line breaks and spaces between child elements unless there is a text node, even an empty one
            $parent->appendChild($doc->createTextNode(''));
        }
        // Formatting elements open at the end of the content so far, outermost first
        $open = [];
        foreach ($segments as ['text' => $text, 'formats' => $formats]) {
            // Compare target element names, so that formats mapped to the same element (e.g. italic and emphasis in JATS) share it
            $names = array_map(fn (string $format) => $this->elementName($format), $formats);
            $common = 0;
            while ($common < count($open) && $common < count($names) && $open[$common]['name'] === $names[$common]) {
                $common++;
            }
            $open = array_slice($open, 0, $common);
            $node = $common ? $open[$common - 1]['node'] : $parent;
            foreach (array_slice($names, $common) as $name) {
                $node = $node->appendChild($doc->createElementNS($this->namespace, $name));
                $open[] = ['name' => $name, 'node' => $node];
            }
            $node->appendChild($doc->createTextNode($text));
        }
    }

    /**
     * Create the target element for a formatting or block name ('italic', 'paragraph', ...).
     */
    private function createElement(DOMDocument $doc, string $name): DOMElement
    {
        return $doc->createElementNS($this->namespace, $this->elementName($name));
    }

    /**
     * Qualified element name for a formatting or block name, with the fallback for formatting the target has no element for.
     */
    private function elementName(string $name): string
    {
        return $this->elementNames[$name] ?? $this->elementNames[self::FALLBACKS[$name]];
    }
}
