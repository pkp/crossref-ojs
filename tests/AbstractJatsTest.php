<?php

/**
 * @file plugins/generic/crossref/tests/AbstractJatsTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under The MIT License. For full terms see the file LICENSE.
 *
 * @class AbstractJatsTest
 *
 * @brief Tests that appendJatsContent() writes stored HTML abstracts as JATS paragraphs and lists with JATS formatting.
 */

namespace APP\plugins\generic\crossref\tests;

use APP\plugins\generic\crossref\classes\HtmlConverter;
use APP\plugins\generic\crossref\CrossrefExportDeployment;
use APP\plugins\generic\crossref\filter\IssueCrossrefXmlFilter;
use DOMDocument;
use Mockery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PKP\tests\PKPTestCase;

#[CoversClass(IssueCrossrefXmlFilter::class)]
#[CoversClass(HtmlConverter::class)]
class AbstractJatsTest extends PKPTestCase
{
    private IssueCrossrefXmlFilter $filter;

    protected function setUp(): void
    {
        parent::setUp();

        $deployment = Mockery::mock(CrossrefExportDeployment::class);
        $deployment->shouldReceive('getJATSNamespace')->andReturn(CrossrefExportDeployment::CROSSREF_XMLNS_JATS);

        $this->filter = $this->getMockBuilder(IssueCrossrefXmlFilter::class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();
        $this->filter->setDeployment($deployment);
    }

    /**
     * Returns the inner XML of a <jats:abstract> element built from the given stored HTML.
     */
    private function createAbstractContent(string $html, bool $formatOutput = false): string
    {
        $doc = new DOMDocument();
        $doc->formatOutput = $formatOutput;
        $doc->appendChild($node = $doc->createElementNS(CrossrefExportDeployment::CROSSREF_XMLNS_JATS, 'jats:abstract'));
        $this->filter->appendJatsContent($doc, $node, $html);
        $xml = '';
        foreach ($node->childNodes as $child) {
            $xml .= $doc->saveXML($child);
        }
        return $xml;
    }

    public static function abstractProvider(): array
    {
        return [
            'paragraphs' => ['<p>First.</p><p>Second.</p>', '<jats:p>First.</jats:p><jats:p>Second.</jats:p>'],
            'whitespace between and in paragraphs' => ["<p>First.</p>\n<p>\n Second  part. </p>\n", '<jats:p>First.</jats:p><jats:p>Second part.</jats:p>'],
            'plain text' => ['Only text.', '<jats:p>Only text.</jats:p>'],
            'line break starts a paragraph' => ['<p>first<br>second</p>', '<jats:p>first</jats:p><jats:p>second</jats:p>'],
            'formatting' => [
                '<p><i>1</i><em>2</em><b>3</b><strong>4</strong><u>5</u>H<sub>2</sub>O m<sup>2</sup></p>',
                '<jats:p><jats:italic>12</jats:italic><jats:bold>34</jats:bold><jats:underline>5</jats:underline>H<jats:sub>2</jats:sub>O m<jats:sup>2</jats:sup></jats:p>',
            ],
            'nested formatting' => ['<b>a <i>b</i> c</b>', '<jats:p><jats:bold>a <jats:italic>b</jats:italic> c</jats:bold></jats:p>'],
            'formatting across a line break' => ['<i>a<br>b</i>', '<jats:p><jats:italic>a</jats:italic></jats:p><jats:p><jats:italic>b</jats:italic></jats:p>'],
            'pasted markup loses its attributes and other tags' => [
                '<p class="MsoNormal" style="margin: 0"><span style="font-family: Calibri">Text with <i style="color: red">style</i>.</span></p>',
                '<jats:p>Text with <jats:italic>style</jats:italic>.</jats:p>',
            ],
            'link text is kept' => ['<p>See <a href="https://example.org">here</a>.</p>', '<jats:p>See here.</jats:p>'],
            'bullet list in a paragraph' => [
                "<p>Aims:</p>\n<ul>\n<li>one</li>\n<li><i>two</i></li>\n</ul>\n<p>End.</p>",
                '<jats:p>Aims:</jats:p><jats:p><jats:list list-type="bullet"><jats:list-item><jats:p>one</jats:p></jats:list-item><jats:list-item><jats:p><jats:italic>two</jats:italic></jats:p></jats:list-item></jats:list></jats:p><jats:p>End.</jats:p>',
            ],
            'ordered list' => ['<ol><li>a</li></ol>', '<jats:p><jats:list list-type="order"><jats:list-item><jats:p>a</jats:p></jats:list-item></jats:list></jats:p>'],
            'nested list follows the item text' => [
                '<ul><li>parent<ol><li>child</li></ol></li></ul>',
                '<jats:p><jats:list list-type="bullet"><jats:list-item><jats:p>parent</jats:p><jats:list list-type="order"><jats:list-item><jats:p>child</jats:p></jats:list-item></jats:list></jats:list-item></jats:list></jats:p>',
            ],
            'nested list outside an item is moved into the item before it' => [
                '<ul><li>a</li><ul><li>b</li></ul></ul>',
                '<jats:p><jats:list list-type="bullet"><jats:list-item><jats:p>a</jats:p><jats:list list-type="bullet"><jats:list-item><jats:p>b</jats:p></jats:list-item></jats:list></jats:list-item></jats:list></jats:p>',
            ],
            'wrongly nested tags are repaired' => ['<b><i>x</b> y</i>', '<jats:p><jats:bold><jats:italic>x</jats:italic></jats:bold> y</jats:p>'],
            'item with paragraphs and a line break' => [
                '<ul><li><p>a</p><p>b<br>c</p></li></ul>',
                '<jats:p><jats:list list-type="bullet"><jats:list-item><jats:p>a</jats:p><jats:p>b</jats:p><jats:p>c</jats:p></jats:list-item></jats:list></jats:p>',
            ],
            'empty items and lists are dropped' => ['<ul><li> </li></ul><p>a</p><ol><li>&nbsp;</li><li>b</li></ol>', '<jats:p>a</jats:p><jats:p><jats:list list-type="order"><jats:list-item><jats:p>b</jats:p></jats:list-item></jats:list></jats:p>'],
            'blocks not in allowed_html are removed by it, their text kept' => ['<h2>Methods</h2><div>We did.</div>', '<jats:p>MethodsWe did.</jats:p>'],
            'blocks not in allowed_html with whitespace between' => ["<h2>Methods</h2>\n<div>We did.</div>", '<jats:p>Methods We did.</jats:p>'],
            'empty paragraphs are skipped' => ["<p>a</p>\n<p>&nbsp;</p>\n<p></p><p>b</p>", '<jats:p>a</jats:p><jats:p>b</jats:p>'],
            'non-breaking space becomes a space' => ['10&nbsp;kg', '<jats:p>10 kg</jats:p>'],
            'ampersand is escaped once' => ['<p>rocks &amp; sand</p>', '<jats:p>rocks &amp; sand</jats:p>'],
            'bare ampersand' => ['Hansen & Pinto', '<jats:p>Hansen &amp; Pinto</jats:p>'],
            'typed angle brackets stay text' => ['<p>a &lt;b&gt; c</p>', '<jats:p>a &lt;b&gt; c</jats:p>'],
            'bare less-than sign' => ['p<0.05 in 10 trials', '<jats:p>p&lt;0.05 in 10 trials</jats:p>'],
            'script content is removed' => ['<p>safe<script>alert(1)</script> text</p>', '<jats:p>safe text</jats:p>'],
            'non-ASCII text' => ['<p>Müller – ½ µm</p>', '<jats:p>Müller – ½ µm</jats:p>'],
            'empty' => ['', ''],
            'only empty markup' => ['<p> </p><p>&nbsp;</p>', ''],
        ];
    }

    #[DataProvider('abstractProvider')]
    public function testAppendJatsContent(string $html, string $expected): void
    {
        $this->assertSame($expected, $this->createAbstractContent($html));
    }

    /**
     * The export is written with formatOutput, which must not add line breaks or spaces to a paragraph's text.
     */
    public function testFormatOutputKeepsParagraphText(): void
    {
        $this->assertSame(
            '<jats:p><jats:italic>a<jats:bold>b</jats:bold></jats:italic><jats:bold>c</jats:bold></jats:p>',
            $this->createAbstractContent('<p><em>a<strong>b</strong></em><strong>c</strong></p>', true)
        );
    }
}
