<?php

/**
 * @file plugins/generic/crossref/filter/trait/CrossrefFilterBuilder.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under The MIT License. For full terms see the file LICENSE.
 *
 * @class CrossrefFilterBuilder
 * @brief Trait with common methods used in the construction of Crossref XML filters.
 *
 */
namespace APP\plugins\generic\crossref\filter\trait;

use APP\core\Application;
use APP\core\Request;
use APP\plugins\generic\crossref\CrossrefExportDeployment;
use DOMDocument;
use DOMElement;
use PKP\core\Dispatcher;
use PKP\core\PKPString;

trait CrossrefFilterBuilder
{
    /**
     * Create and return the head node 'head'.
     */
    public function createHeadNode(DOMDocument $doc): DOMElement
    {
        /** @var CrossrefExportDeployment $deployment */
        $deployment = $this->getDeployment();
        $context = $deployment->getContext();
        $plugin = $deployment->getPlugin();
        $headNode = $doc->createElementNS($deployment->getNamespace(), 'head');
        $headNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'doi_batch_id', htmlspecialchars($context->getData('acronym', $context->getPrimaryLocale()) . '_' . time(), ENT_COMPAT, 'UTF-8')));
        $headNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'timestamp', date('YmdHisv')));
        $depositorNode = $doc->createElementNS($deployment->getNamespace(), 'depositor');
        $depositorName = $plugin->getSetting($context->getId(), 'depositorName');
        if (empty($depositorName)) {
            $depositorName = $context->getData('supportName');
        }
        $depositorEmail = $plugin->getSetting($context->getId(), 'depositorEmail');
        if (empty($depositorEmail)) {
            $depositorEmail = $context->getData('supportEmail');
        }
        $depositorNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'depositor_name', htmlspecialchars($depositorName, ENT_COMPAT, 'UTF-8')));
        $depositorNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'email_address', htmlspecialchars($depositorEmail, ENT_COMPAT, 'UTF-8')));
        $headNode->appendChild($depositorNode);
        $publisherInstitution = $context->getData('publisherInstitution');
        $headNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'registrant', htmlspecialchars($publisherInstitution, ENT_COMPAT, 'UTF-8')));
        return $headNode;
    }

    /**
     * Create and return the DOI data node 'doi_data'.
     */
    public function createDOIDataNode(DOMDocument $doc, string $doi, string $url): DOMElement
    {
        $deployment = $this->getDeployment();
        $doiDataNode = $doc->createElementNS($deployment->getNamespace(), 'doi_data');
        $doiDataNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'doi', htmlspecialchars($doi, ENT_COMPAT, 'UTF-8')));
        $doiDataNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'resource', $url));
        return $doiDataNode;
    }

    /**
     * Helper to ensure dispatcher is available even when called from CLI tools
     */
    protected function _getDispatcher(Request $request): Dispatcher
    {
        $dispatcher = $request?->getDispatcher();
        if ($dispatcher === null) {
            $dispatcher = Application::get()->getDispatcher();
        }
        return $dispatcher;
    }

    /**
     * Create and return the root node 'doi_batch'.
     */
    public function createRootNode(DOMDocument $doc): DOMElement
    {
        /** @var CrossrefExportDeployment $deployment */
        $deployment = $this->getDeployment();
        $rootNode = $doc->createElementNS($deployment->getNamespace(), $deployment->getRootElementName());
        $rootNode->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xsi', $deployment->getXmlSchemaInstance());
        $rootNode->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:jats', $deployment->getJATSNamespace());
        $rootNode->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:ai', $deployment->getAINamespace());
        $rootNode->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:rel', $deployment->getRelNamespace());
        $rootNode->setAttribute('version', $deployment->getXmlSchemaVersion());
        $rootNode->setAttribute('xsi:schemaLocation', $deployment->getNamespace() . ' ' . $deployment->getSchemaFilename());
        return $rootNode;
    }

    /**
     * Append stored HTML (e.g. a publication title) to a node, keeping the tags Crossref accepts as face markup.
     * The HTML is first reduced to allowed_html, as on the website. Face markup is inline only, so line breaks and
     * the remaining paragraphs and other blocks become a space, and list items are separated by "; ".
     */
    public function appendFaceMarkup(DOMDocument $doc, DOMElement $parent, string $html): void
    {
        if ($html === '') {
            return;
        }
        $source = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $source->loadHTML('<?xml encoding="UTF-8"><body>' . PKPString::stripUnsafeHtml($html) . '</body>', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $body = $source->getElementsByTagName('body')->item(0);
        if (!$body) {
            return;
        }
        $fragment = $doc->createDocumentFragment();
        $this->copyFaceMarkup($doc, $fragment, $body);

        // Collapse runs of whitespace, non-breaking spaces (e.g. of empty paragraphs) included, into one space,
        // also across text nodes, and trim both ends
        $textNodes = iterator_to_array((new \DOMXPath($doc))->query('.//text()', $fragment));
        $afterSpace = true;
        foreach ($textNodes as $textNode) {
            $text = preg_replace('/[ \t\n\r\f\v\x{00A0}]+/u', ' ', $textNode->nodeValue);
            if ($afterSpace && str_starts_with($text, ' ')) {
                $text = substr($text, 1);
            }
            $textNode->nodeValue = $text;
            if ($text !== '') {
                $afterSpace = str_ends_with($text, ' ');
            }
        }
        foreach (array_reverse($textNodes) as $textNode) {
            if ($textNode->nodeValue !== '') {
                $textNode->nodeValue = rtrim($textNode->nodeValue, ' ');
                break;
            }
        }

        if ($fragment->textContent !== '') {
            $parent->appendChild($fragment);
        }
    }

    /**
     * Copy the children of an HTML node into a Crossref node: face markup is kept, other tags are dropped and their text kept.
     */
    private function copyFaceMarkup(DOMDocument $doc, \DOMNode $parent, \DOMNode $from): void
    {
        /** @var CrossrefExportDeployment $deployment */
        $deployment = $this->getDeployment();
        $faces = ['b', 'strong', 'i', 'em', 'u', 'sup', 'sub'];
        $blocks = ['p', 'div', 'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'blockquote', 'pre', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'table', 'tr', 'td', 'th'];
        $isList = in_array(strtolower($from->nodeName), ['ul', 'ol']);
        foreach ($from->childNodes as $child) {
            if ($child instanceof \DOMText) {
                // Whitespace between list items would end up in front of the "; "
                if (!$isList || trim($child->nodeValue) !== '') {
                    $parent->appendChild($doc->createTextNode($child->nodeValue));
                }
            } elseif ($child instanceof DOMElement) {
                $name = strtolower($child->nodeName);
                if ($name === 'br') {
                    $parent->appendChild($doc->createTextNode(' '));
                } elseif (in_array($name, $faces)) {
                    $parent->appendChild($node = $doc->createElementNS($deployment->getNamespace(), $name));
                    $this->copyFaceMarkup($doc, $node, $child);
                } elseif ($name === 'li') {
                    $previousIsItem = strtolower($child->previousElementSibling?->nodeName ?? '') === 'li';
                    $nextIsItem = strtolower($child->nextElementSibling?->nodeName ?? '') === 'li';
                    $parent->appendChild($doc->createTextNode($previousIsItem ? '; ' : ' '));
                    $this->copyFaceMarkup($doc, $parent, $child);
                    if (!$nextIsItem) {
                        $parent->appendChild($doc->createTextNode(' '));
                    }
                } elseif (in_array($name, $blocks)) {
                    $parent->appendChild($doc->createTextNode(' '));
                    $this->copyFaceMarkup($doc, $parent, $child);
                    $parent->appendChild($doc->createTextNode(' '));
                } else {
                    $this->copyFaceMarkup($doc, $parent, $child);
                }
            }
        }
    }
}
