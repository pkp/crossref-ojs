<?php

/**
 * @file plugins/generic/crossref/tests/TitleFaceMarkupTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under The MIT License. For full terms see the file LICENSE.
 *
 * @class TitleFaceMarkupTest
 *
 * @brief Tests that appendFaceMarkup() writes stored HTML titles as Crossref face markup,
 *   escaping each character once.
 */

namespace APP\plugins\generic\crossref\tests;

use APP\plugins\generic\crossref\CrossrefExportDeployment;
use APP\plugins\generic\crossref\filter\IssueCrossrefXmlFilter;
use DOMDocument;
use Mockery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PKP\tests\PKPTestCase;

#[CoversClass(IssueCrossrefXmlFilter::class)]
class TitleFaceMarkupTest extends PKPTestCase
{
    private IssueCrossrefXmlFilter $filter;

    protected function setUp(): void
    {
        parent::setUp();

        $deployment = Mockery::mock(CrossrefExportDeployment::class);
        $deployment->shouldReceive('getNamespace')->andReturn(CrossrefExportDeployment::CROSSREF_XMLNS);

        $this->filter = $this->getMockBuilder(IssueCrossrefXmlFilter::class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();
        $this->filter->setDeployment($deployment);
    }

    /**
     * Returns the inner XML of a <title> element built from the given stored HTML.
     */
    private function createTitleContent(string $html): string
    {
        $doc = new DOMDocument();
        // As in the export, where it must not add line breaks or spaces to the title
        $doc->formatOutput = true;
        $node = $doc->createElementNS(CrossrefExportDeployment::CROSSREF_XMLNS, 'title');
        $this->filter->appendFaceMarkup($doc, $node, $html);
        $xml = $doc->saveXML($node);
        return preg_replace('/^<title[^>]*>|<\/title>$/', '', $xml);
    }

    public static function titleProvider(): array
    {
        return [
            'ampersand saved by the title box' => ['rocks &amp; sand', 'rocks &amp; sand'],
            'bare ampersand of an older title' => ['Hansen & Pinto: Reason Reclaimed', 'Hansen &amp; Pinto: Reason Reclaimed'],
            'italic word' => ['trees &amp; <i>shrubs</i>', 'trees &amp; <i>shrubs</i>'],
            'typed angle brackets stay text' => ['a &lt;b&gt; c', 'a &lt;b&gt; c'],
            'only face markup' => ['<i>a<b>b</b></i><b>c</b>', '<i>a<b>b</b></i><b>c</b>'],
            'strong and em are kept' => ['<strong>x</strong><em>y</em>', '<strong>x</strong><em>y</em>'],
            'all supported face markup is kept' => ['<b>1</b><i>2</i><u>3</u><sup>4</sup><sub>5</sub>', '<b>1</b><i>2</i><u>3</u><sup>4</sup><sub>5</sub>'],
            'line break becomes a space' => ['first<br>second<br />third', 'first second third'],
            'bare less-than sign of an older title' => ['p<0.05 in 10 trials', 'p&lt;0.05 in 10 trials'],
            'script content is removed' => ['safe<script>alert(1)</script> text', 'safe text'],
            'other tags are dropped and the text kept' => ['<span>a</span> <a href="https://example.org">b</a>', 'a b'],
            'prefix with an apostrophe' => ['L&#039; title', 'L\' title'],
            'paragraphs are separated by a space' => ["<p>First.</p>\n<p>Second <b>bold</b>.</p>", 'First. Second <b>bold</b>.'],
            'list items are separated by a semicolon' => ["<p>Aims:</p>\n<ul>\n<li>b</li>\n<li><i>c</i></li>\n</ul>\n<p>End.</p>", 'Aims: b; <i>c</i> End.'],
            'blocks not in allowed_html are removed by it, their text kept' => ['<h2>A</h2><div>B</div>', 'AB'],
            'blocks not in allowed_html with whitespace between' => ["<h2>A</h2>\n<div>B</div>", 'A B'],
            'empty paragraph between paragraphs' => ["<p>a</p>\n<p>&nbsp;</p>\n<p>b</p>", 'a b'],
            'non-breaking space next to a space' => ['a <b>&nbsp;x</b>', 'a <b>x</b>'],
            'pasted markup loses its attributes' => ['<p class="MsoNormal"><span style="font-family: Calibri">x <i style="color: red">y</i></span></p>', 'x <i>y</i>'],
            'spaces are collapsed and trimmed' => [" <p> a  \n b </p> ", 'a b'],
            'space inside face markup is kept' => ['a<i> b </i>c', 'a<i> b </i>c'],
            'non-breaking space becomes a space' => ['10&nbsp;kg', '10 kg'],
            'non-breaking spaces at the ends are trimmed' => ['<p>&nbsp;</p><p>a</p><p>&nbsp;</p>', 'a'],
            'only empty markup' => ['<p> </p><p><b></b></p><p>&nbsp;</p>', ''],
            'empty' => ['', ''],
        ];
    }

    #[DataProvider('titleProvider')]
    public function testAppendFaceMarkup(string $html, string $expected): void
    {
        $this->assertSame($expected, $this->createTitleContent($html));
    }
}
