<?php

/**
 * @file plugins/generic/crossref/tests/ContributorRolesTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under The MIT License. For full terms see the file LICENSE.
 *
 * @class ContributorRolesTest
 *
 * @brief Tests that appendRoleNodes() writes the Crossref and CRediT <role> elements,
 *   and that organizations get a single contributor_role attribute.
 */

namespace APP\plugins\generic\crossref\tests;

use APP\author\Author;
use APP\plugins\generic\crossref\CrossrefExportDeployment;
use APP\plugins\generic\crossref\filter\ArticleCrossrefXmlFilter;
use APP\publication\DAO;
use APP\publication\Publication;
use DOMDocument;
use Mockery;
use PHPUnit\Framework\Attributes\CoversClass;
use PKP\author\contributorRole\ContributorRoleIdentifier;
use PKP\author\contributorRole\ContributorType;
use PKP\core\Registry;
use PKP\services\PKPSchemaService;
use PKP\site\Site;
use PKP\tests\PKPTestCase;

#[CoversClass(ArticleCrossrefXmlFilter::class)]
class ContributorRolesTest extends PKPTestCase
{
    private Publication $publication;
    private ArticleCrossrefXmlFilter $filter;

    protected function getMockedRegistryKeys(): array
    {
        // Keep the parent's keys (e.g. 'request' from mockRequest()), or they leak into the next test.
        return [...parent::getMockedRegistryKeys(), 'site'];
    }

    protected function setUp(): void
    {
        parent::setUp();

        // getLocalePrecedence() accesses the request and site — set up minimal mocks.
        $mockSite = Mockery::mock(Site::class);
        $mockSite->shouldReceive('getPrimaryLocale')->andReturn('en');
        Registry::set('site', $mockSite);
        $this->mockRequest();

        $this->publication = (new DAO(new PKPSchemaService()))->newDataObject();

        $this->filter = $this->getMockBuilder(ArticleCrossrefXmlFilter::class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();
    }

    private function setupDeployment(): void
    {
        $deployment = Mockery::mock(CrossrefExportDeployment::class);
        $deployment->shouldReceive('getNamespace')->andReturn(CrossrefExportDeployment::CROSSREF_XMLNS);
        $this->filter->setDeployment($deployment);
    }

    private function createAuthor(array $roleIdentifiers, array $creditRoles = []): Author
    {
        $author = new Author();
        $author->setData('contributorRoles', array_map(
            fn (ContributorRoleIdentifier $role) => ['contributor_role_identifier' => $role->getName()],
            $roleIdentifiers
        ));
        $author->setData('creditRoles', $creditRoles);
        return $author;
    }

    private function createXml(Author $author): string
    {
        $doc = new DOMDocument();
        $xml = $doc->createElementNS(CrossrefExportDeployment::CROSSREF_XMLNS, 'person_name');
        $this->filter->appendRoleNodes($doc, $xml, $author);
        return $xml->ownerDocument->saveXML($xml);
    }

    private function createContributorsXml(Author $author): string
    {
        $author->setData('contributorType', ContributorType::ORGANIZATION->getName());
        $author->setData('organizationName', 'Test Organization', 'en');
        $this->publication->setData('locale', 'en');
        $this->publication->setData('authors', [$author]);

        $xml = $this->filter->createContributorsNode(new DOMDocument(), $this->publication);
        return $xml->ownerDocument->saveXML($xml);
    }

    /**
     * Test Crossref roles
     */
    public function testCrossrefRoles(): void
    {
        $author = $this->createAuthor([ContributorRoleIdentifier::AUTHOR, ContributorRoleIdentifier::REVIEW_ASSISTANT]);

        $this->setupDeployment();
        $xmlString = $this->createXml($author);

        $this->assertStringContainsString('<role type="author" vocab="crossref"/><role type="review-assistant" vocab="crossref"/>', $xmlString);
    }

    /**
     * Test Crossref and Credit roles
     */
    public function testCreditRoles(): void
    {
        $author = $this->createAuthor([ContributorRoleIdentifier::AUTHOR], [
            ['role' => 'https://credit.niso.org/contributor-roles/conceptualization/', 'degree' => 'LEAD'],
            ['role' => 'https://credit.niso.org/contributor-roles/data-curation/', 'degree' => null],
        ]);

        $this->setupDeployment();
        $xmlString = $this->createXml($author);

        $this->assertStringContainsString(
            '<role type="author" vocab="crossref"/>'
            . '<role type="conceptualization" vocab="credit"/>'
            . '<role type="data-curation" vocab="credit"/>',
            $xmlString
        );
    }

    /**
     * Test without any roles
     */
    public function testNoRoles(): void
    {
        $this->setupDeployment();
        $xmlString = $this->createXml(new Author());

        $this->assertStringNotContainsString('<role', $xmlString);
    }

    /**
     * Test that organizations gets the author role when not first
     */
    public function testOrganizationPrefersAuthorRole(): void
    {
        $author = $this->createAuthor([ContributorRoleIdentifier::EDITOR, ContributorRoleIdentifier::AUTHOR]);

        $this->setupDeployment();
        $xmlString = $this->createContributorsXml($author);

        $this->assertStringContainsString('contributor_role="author"', $xmlString);
        $this->assertStringNotContainsString('<role', $xmlString);
    }

    /**
     * Test that organizations gets the first role when not author role available
     */
    public function testOrganizationWithoutAuthorRoleUsesFirstRole(): void
    {
        $author = $this->createAuthor([ContributorRoleIdentifier::REVIEW_ASSISTANT, ContributorRoleIdentifier::EDITOR]);

        $this->setupDeployment();
        $xmlString = $this->createContributorsXml($author);

        $this->assertStringContainsString('contributor_role="review-assistant"', $xmlString);
        $this->assertStringNotContainsString('<role', $xmlString);
    }
}
