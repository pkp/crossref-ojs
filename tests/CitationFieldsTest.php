<?php

/**
 * @file plugins/generic/crossref/tests/CitationFieldsTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under The MIT License. For full terms see the file LICENSE.
 *
 * @class CitationFieldsTest
 *
 * @brief Tests that citation fields the Crossref schema refuses are left out of the deposit.
 */

namespace APP\plugins\generic\crossref\tests;

use APP\plugins\generic\crossref\CrossrefExportDeployment;
use APP\plugins\generic\crossref\filter\ArticleCrossrefXmlFilter;
use DOMDocument;
use Mockery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PKP\citation\Citation;
use PKP\tests\PKPTestCase;

#[CoversClass(ArticleCrossrefXmlFilter::class)]
class CitationFieldsTest extends PKPTestCase
{
    public static function fieldProvider(): array
    {
        return [
            'ISSN' => ['sourceIssn', '2167-8359', '<issn>2167-8359</issn>'],
            'ISSN without hyphen' => ['sourceIssn', '21678359', '<issn>21678359</issn>'],
            'ISSN with lower case x' => ['sourceIssn', '0000-000x', '<issn>0000-000X</issn>'],
            'ISSN with a space' => ['sourceIssn', '1234 5678', ''],
            'volume with an ampersand' => ['volume', 'Suppl. 1 & 2', '<volume>Suppl. 1 &amp; 2</volume>'],
            'volume 0' => ['volume', '0', '<volume>0</volume>'],
            'volume of 32 characters' => ['volume', str_repeat('ü', 32), '<volume>' . str_repeat('ü', 32) . '</volume>'],
            'volume over 32 characters' => ['volume', str_repeat('1', 33), ''],
            'issue' => ['issue', '7442', '<issue>7442</issue>'],
            'issue over 32 characters' => ['issue', str_repeat('1', 33), ''],
            'first page' => ['firstPage', 'e49', '<first_page>e49</first_page>'],
            'first page over 32 characters' => ['firstPage', str_repeat('1', 33), ''],
            'empty first page' => ['firstPage', '', ''],
        ];
    }

    #[DataProvider('fieldProvider')]
    public function testStructuredCitationField(string $field, string $value, string $expected): void
    {
        $deployment = Mockery::mock(CrossrefExportDeployment::class);
        $deployment->shouldReceive('getNamespace')->andReturn(CrossrefExportDeployment::CROSSREF_XMLNS);

        $filter = $this->getMockBuilder(ArticleCrossrefXmlFilter::class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();
        $filter->setDeployment($deployment);

        $citation = new Citation();
        $citation->setData($field, $value);

        $doc = new DOMDocument('1.0', 'utf-8');
        $node = $doc->createElementNS(CrossrefExportDeployment::CROSSREF_XMLNS, 'citation');
        $doc->appendChild($node);
        $filter->appendStructuredCitationElements($doc, $node, $citation);

        $xml = preg_replace('/^<citation[^>]*>|<\/citation>$/', '', $doc->saveXML($node));
        $this->assertSame($expected, $xml);
    }
}
