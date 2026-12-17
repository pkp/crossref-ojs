<?php

/**
 * @file plugins/generic/crossref/filter/ArticleCrossrefXmlFilter.php
 *
 * Copyright (c) 2014-2026 Simon Fraser University
 * Copyright (c) 2000-2026 John Willinsky
 * Distributed under The MIT License. For full terms see the file LICENSE.
 *
 * @class ArticleCrossrefXmlFilter
 *
 * @ingroup plugins_generic_crossref
 *
 * @brief Class that converts an Article to a Crossref XML document.
 */

namespace APP\plugins\generic\crossref\filter;

use APP\author\Author;
use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\crossref\CrossrefExportDeployment;
use APP\publication\Publication;
use APP\submission\Submission;
use DOMDocument;
use DOMElement;
use Illuminate\Support\Carbon;
use PKP\author\contributorRole\ContributorRoleIdentifier;
use PKP\author\contributorRole\ContributorType;
use PKP\citation\Citation;
use PKP\citation\enum\CitationSourceType;
use PKP\citation\enum\CitationType;
use PKP\context\Context;
use PKP\core\PKPApplication;
use PKP\dataCitation\DataCitation;
use PKP\db\DAORegistry;
use PKP\filter\FilterGroup;
use PKP\i18n\LocaleConversion;
use PKP\publication\PKPPublication;
use PKP\submission\GenreDAO;
use PKP\submission\reviewAssignment\ReviewAssignment;
use PKP\submission\reviewer\recommendation\ReviewerRecommendation;
use PKP\submission\reviewRound\ReviewRoundDAO;
use PKP\user\Collector as UserCollector;
use PKP\user\User;

class ArticleCrossrefXmlFilter extends IssueCrossrefXmlFilter
{
    // DOIs of already-processed publication versions
    protected array $versionsDois = [];

    /**
     * Reviews to list in the Crossmark, keyed by submission ID
     *
     * @var array<int, array<array{reviewerId: int, publicationId: int, dateCompleted: string, assertionName: string, doiUrl: string, value: string}>>
     */
    protected array $crossmarkReviews = [];

    /**
     * Constructor
     *
     * @param FilterGroup $filterGroup
     */
    public function __construct($filterGroup)
    {
        parent::__construct($filterGroup);
        $this->setDisplayName('Crossref XML article export');
    }

    /**
     * @see \PKP\filter\Filter::process()
     *
     * @param array $pubObjects Array of Submissions
     *
     * @return DOMDocument
     */
    public function &process(&$pubObjects)
    {
        // Create the XML document
        $doc = new DOMDocument('1.0', 'utf-8');
        $doc->preserveWhiteSpace = false;
        $doc->formatOutput = true;
        /** @var CrossrefExportDeployment $deployment */
        $deployment = $this->getDeployment();
        $context = $deployment->getContext();
        $plugin = $deployment->getPlugin();

        // Create the root node
        $rootNode = $this->createRootNode($doc);
        $doc->appendChild($rootNode);

        // Create and append the 'head' node and all parts inside it
        $rootNode->appendChild($this->createHeadNode($doc));

        // Create and append the 'body' node that contains everything
        $bodyNode = $doc->createElementNS($deployment->getNamespace(), 'body');
        $rootNode->appendChild($bodyNode);

        if ($this->usesCrossmark()) {
            $this->loadCrossmarkReviews($pubObjects);
        }

        foreach ($pubObjects as $pubObject) {
            if (!$context->getData(Context::SETTING_DOI_VERSIONING)) {
                $publication = $pubObject->getCurrentPublication();
                $journalNode = $this->createSubmissionJournalNode($doc, $pubObject, $publication);
                $bodyNode->appendChild($journalNode);
            } else {
                $latestMinorPublications = Repo::doi()->getLatestMinorPublicationsForDoiDeposit($pubObject->getData('publications'));
                foreach ($latestMinorPublications as $publicationsByMajor) {
                    foreach ($publicationsByMajor as $publication) {
                        $journalNode = $this->createSubmissionJournalNode($doc, $pubObject, $publication);
                        $bodyNode->appendChild($journalNode);
                        $this->versionsDois[] = $publication->getDoi();
                    }
                }
            }
            $this->versionsDois = [];
        }
        return $doc;
    }

    //
    // Submission conversion functions
    //
    /**
     * Create and return the journal node 'journal'.
     */
    public function createSubmissionJournalNode(DOMDocument $doc, Submission $pubObject, Publication $publication): DOMElement
    {
        /** @var CrossrefExportDeployment $deployment */
        $deployment = $this->getDeployment();

        $journalNode = $doc->createElementNS($deployment->getNamespace(), 'journal');
        $journalNode->appendChild($this->createJournalMetadataNode($doc, $publication));
        $issueNode = $this->createSubmissionJournalIssueNode($doc, $publication);
        if ($issueNode) {
            $journalNode->appendChild($issueNode);
        }
        $journalNode->appendChild($this->createJournalArticleNode($doc, $publication, $pubObject));
        return $journalNode;
    }

    /**
     * Create and return the journal issue node 'journal_issue'.
     */
    public function createSubmissionJournalIssueNode(DOMDocument $doc, Publication $publication): ?DOMElement
    {
        /** @var CrossrefExportDeployment $deployment */
        $deployment = $this->getDeployment();
        $context = $deployment->getContext();
        $cache = $deployment->getCache();

        $issueId = $publication->getData('issueId');

        if (!$issueId) {
            return null;
        }

        if ($cache->isCached('issues', $issueId)) {
            $issue = $cache->get('issues', $issueId);
        } else {
            $issue = Repo::issue()->get($issueId);
            $issue = $issue->getJournalId() == $context->getId() ? $issue : null;
            if ($issue) {
                $cache->add($issue, null);
            }
        }
        return parent::createJournalIssueNode($doc, $issue);
    }

    /**
     * Create and return the journal article node 'journal_article'.
     */
    public function createJournalArticleNode(DOMDocument $doc, Publication $publication, Submission $submission): DOMElement
    {
        /** @var CrossrefExportDeployment $deployment */
        $deployment = $this->getDeployment();
        $context = $deployment->getContext();
        $request = Application::get()->getRequest();

        $locale = $publication->getData('locale');

        $journalArticleNode = $doc->createElementNS($deployment->getNamespace(), 'journal_article');
        $journalArticleNode->setAttribute('publication_type', 'full_text');
        $journalArticleNode->setAttribute('language', \Locale::getPrimaryLanguage($locale));

        // titles
        $titleLanguages = array_keys($publication->getTitles());
        // Crossref limits to 20 titles maximum, ensure the primary locale is first
        $primaryLanguageIndex = array_search($locale, $titleLanguages);
        if ($primaryLanguageIndex) {
            unset($titleLanguages[$primaryLanguageIndex]);
            array_unshift($titleLanguages, $locale);
        }
        $languageCounter = 1;
        foreach ($titleLanguages as $lang) {
            $titlesNode = $doc->createElementNS($deployment->getNamespace(), 'titles');
            $titlesNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'title'));
            $this->appendFaceMarkup($doc, $node, $publication->getLocalizedTitle($lang, 'html'));
            if ($subtitle = $publication->getLocalizedSubTitle($lang, 'html')) {
                $titlesNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'subtitle'));
                $this->appendFaceMarkup($doc, $node, $subtitle);
            }
            $journalArticleNode->appendChild($titlesNode);
            $languageCounter++;
            if ($languageCounter > 20) {
                break;
            }
        }

        // contributors
        $contributorsNode = $this->createContributorsNode($doc, $publication);
        if ($contributorsNode->hasChildNodes()) {
            $journalArticleNode->appendChild($contributorsNode);
        }

        // jats:abstract
        $this->appendAbstractNode($doc, $journalArticleNode, $publication);

        // publication_date
        if ($datePublished = $publication->getData('datePublished')) {
            $journalArticleNode->appendChild($this->createDateNode($doc, $datePublished, 'publication_date'));
        }

        // pages
        // Crossref requires first_page and last_page of any contiguous range, then any other ranges go in other_pages
        $pages = $publication->getPageArray();
        if (!empty($pages)) {
            $firstRange = array_shift($pages);
            $firstPage = array_shift($firstRange);
            if (count($firstRange)) {
                // There is a first page and last page for the first range
                $lastPage = array_shift($firstRange);
            } else {
                // There is not a range in the first segment
                $lastPage = '';
            }
            // Crossref accepts no punctuation in first_page or last_page
            if ((!empty($firstPage) || $firstPage === '0') && !preg_match('/[^[:alnum:]]/', $firstPage) && !preg_match('/[^[:alnum:]]/', $lastPage)) {
                $pagesNode = $doc->createElementNS($deployment->getNamespace(), 'pages');
                $pagesNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'first_page', $firstPage));
                if ($lastPage != '') {
                    $pagesNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'last_page', $lastPage));
                }
                $otherPages = '';
                foreach ($pages as $range) {
                    $otherPages .= ($otherPages ? ',' : '') . implode('-', $range);
                }
                if ($otherPages != '') {
                    $pagesNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'other_pages', $otherPages));
                }
                $journalArticleNode->appendChild($pagesNode);
            }
        }

        // article number
        if ($publication->getData('articleNumber')) {
            $publisherItemNode = $doc->createElementNS($deployment->getNamespace(), 'publisher_item');
            $articleNumberNode = $doc->createElementNS($deployment->getNamespace(), 'item_number', $publication->getData('articleNumber'));
            $articleNumberNode->setAttribute('item_number_type', 'article_number');
            $publisherItemNode->appendChild($articleNumberNode);
            $journalArticleNode->appendChild($publisherItemNode);
        }

        if ($this->usesCrossmark()) {
            // crossmark
            $this->appendCrossmarkNode($doc, $journalArticleNode, $this->versionsDois, $publication, $submission);
        } else {
            // if no crossmark element is used, append program nodes here
            // fr:program (FundRef)
            $this->appendFundrefNode($doc, $journalArticleNode, $submission);
            // ai:program (AccessIndicators) element, that contains the license URL
            $this->appendProgramNode($doc, $journalArticleNode, $publication);
        }

        // rel:program — DOI versioning relations (if enabled) and data citation relations
        $versionsDois = $context->getData(Context::SETTING_DOI_VERSIONING) ? $this->versionsDois : [];
        $this->appendRelationships($doc, $journalArticleNode, $versionsDois, $publication);

        // doi_data
        $dispatcher = $this->_getDispatcher($request);
        if ($context->getData(Context::SETTING_DOI_VERSIONING)) {
            $url = $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $context->getPath(), 'article', 'view', [$publication->getData('urlPath') ?? $submission->getId(), 'version', $publication->getId()], null, null, true, '');
        } else {
            $url = $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $context->getPath(), 'article', 'view', [$publication->getData('urlPath') ?? $submission->getId()], null, null, true, '');
        }
        $doiDataNode = $this->createDOIDataNode($doc, $publication->getDoi(), $url);

        // Append galley files and collection nodes to the DOI data node
        $galleys = $publication->getData('galleys');
        // All full-texts, PDF full-texts and remote galleys for text-mining and as-crawled URL
        $submissionGalleys = $pdfGalleys = $remoteGalleys = [];
        // preferred PDF full-text for the as-crawled URL
        $pdfGalleyInArticleLocale = null;
        // Also collect supplementary files with DOIs for the component list
        $componentGalleys = [];
        $genreDao = DAORegistry::getDAO('GenreDAO'); /** @var GenreDAO $genreDao */
        foreach ($galleys as $galley) {
            // Only include supplementary files that have a DOI
            if (!$galley->getData('urlRemote')) {
                $galleyFile = $galley->getFile();
                if ($galleyFile) {
                    $genre = $genreDao->getById($galleyFile->getGenreId());
                    if ($genre->getSupplementary()) {
                        if ($galley->getDoi()) {
                            // construct the array key with galley best ID and locale needed for the component node
                            $componentGalleys[] = $galley;
                        }
                    } else {
                        $submissionGalleys[] = $galley;
                        if ($galley->isPdfGalley()) {
                            $pdfGalleys[] = $galley;
                            if (!$pdfGalleyInArticleLocale && $galley->getLocale() == $locale) {
                                $pdfGalleyInArticleLocale = $galley;
                            }
                        }
                    }
                }
            } else {
                $remoteGalleys[] = $galley;
            }
        }
        // as-crawled URLs
        $asCrawledGalleys = [];
        if ($pdfGalleyInArticleLocale) {
            $asCrawledGalleys = [$pdfGalleyInArticleLocale];
        } elseif (!empty($pdfGalleys)) {
            $asCrawledGalleys = [$pdfGalleys[0]];
        } else {
            $asCrawledGalleys = $submissionGalleys;
        }
        // as-crawled URL - collection nodes
        $this->appendAsCrawledCollectionNodes($doc, $doiDataNode, $publication, $submission, $asCrawledGalleys);
        // text-mining - collection nodes
        $submissionGalleys = array_merge($submissionGalleys, $remoteGalleys);
        $this->appendTextMiningCollectionNodes($doc, $doiDataNode, $publication, $submission, $submissionGalleys);

        $journalArticleNode->appendChild($doiDataNode);


        $this->appendCitationListNode($doc, $journalArticleNode, $publication);

        // component_list (supplementary files)
        if (!empty($componentGalleys)) {
            $journalArticleNode->appendChild($this->createComponentListNode($doc, $publication, $submission, $componentGalleys));
        }

        return $journalArticleNode;
    }

    /**
     * Create contributors node.
     */
    public function createContributorsNode(DOMDocument $doc, Publication $publication): DOMElement
    {
        /** @var CrossrefExportDeployment $deployment */
        $deployment = $this->getDeployment();

        $locale = $publication->getData('locale');

        $contributorsNode = $doc->createElementNS($deployment->getNamespace(), 'contributors');

        $isFirst = true;
        foreach ($publication->getData('authors') as $author) {
            /** @var Author $author */
            $contributorType = $author->getData('contributorType');
            $sequence = $isFirst ? 'first' : 'additional';

            // Contributor type ORGANIZATION
            if ($contributorType === ContributorType::ORGANIZATION->getName()) {
                $organizationNode = $doc->createElementNS($deployment->getNamespace(), 'organization', htmlspecialchars($author->getLocalizedOrganizationName($locale), ENT_COMPAT, 'UTF-8'));
                $organizationNode->setAttribute('sequence', $sequence);
                // Organization does not support the new role elements and only allows one contributor_role attribute.
                // Prioritize AUTHOR if present, otherwise use the first role.
                $contribRoleIds = $author->getContributorRoleIdentifiers();
                if (!empty($contribRoleIds)) {
                    $contributorRole = in_array(ContributorRoleIdentifier::AUTHOR->getName(), $contribRoleIds)
                        ? ContributorRoleIdentifier::AUTHOR->getName()
                        : $contribRoleIds[0];
                    $organizationNode->setAttribute('contributor_role', strtolower(str_replace('_', '-', $contributorRole)));
                }
                $contributorsNode->appendChild($organizationNode);
                $isFirst = false;
                continue;
            }

            // Contributor type ANONYMOUS
            if ($contributorType === ContributorType::ANONYMOUS->getName()) {
                $anonymousNode = $doc->createElementNS($deployment->getNamespace(), 'anonymous');
                $anonymousNode->setAttribute('sequence', $sequence);
                $this->appendRoleNodes($doc, $anonymousNode, $author);
                $this->appendAffiliationsNode($doc, $anonymousNode, $author, $locale);
                $contributorsNode->appendChild($anonymousNode);
                $isFirst = false;
                continue;
            }

            // Contributor type PERSON
            $personNameNode = $doc->createElementNS($deployment->getNamespace(), 'person_name');
            $personNameNode->setAttribute('sequence', $sequence);

            $familyNames = $author->getFamilyName(null);
            $givenNames = $author->getGivenName(null);

            // Check if both givenName and familyName is set for the submission language.
            if (!empty($familyNames[$locale]) && !empty($givenNames[$locale])) {
                $personNameNode->setAttribute('language', \Locale::getPrimaryLanguage($locale));
                $personNameNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'given_name', htmlspecialchars($givenNames[$locale], ENT_COMPAT, 'UTF-8')));
                $personNameNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'surname', htmlspecialchars($familyNames[$locale], ENT_COMPAT, 'UTF-8')));
            } else {
                $personNameNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'surname', htmlspecialchars($givenNames[$locale], ENT_COMPAT, 'UTF-8')));
            }

            $this->appendRoleNodes($doc, $personNameNode, $author);
            $this->appendAffiliationsNode($doc, $personNameNode, $author, $locale);

            if ($author->getData('orcid')) {
                $orcidNode = $doc->createElementNS($deployment->getNamespace(), 'ORCID', $author->getData('orcid'));
                $orcidAuthenticated = $author->getData('orcidIsVerified') ? 'true' : 'false';
                $orcidNode->setAttribute('authenticated', $orcidAuthenticated);
                $personNameNode->appendChild($orcidNode);
            }

            if (!empty($familyNames[$locale]) && !empty($givenNames[$locale])) {
                $hasAltName = false;
                foreach ($familyNames as $otherLocal => $familyName) {
                    if ($otherLocal != $locale && isset($familyName) && !empty($familyName)) {
                        if (!$hasAltName) {
                            $altNameNode = $doc->createElementNS($deployment->getNamespace(), 'alt-name');
                            $personNameNode->appendChild($altNameNode);
                            $hasAltName = true;
                        }

                        $nameNode = $doc->createElementNS($deployment->getNamespace(), 'name');
                        $nameNode->setAttribute('language', \Locale::getPrimaryLanguage($otherLocal));

                        $nameNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'surname', htmlspecialchars($familyName, ENT_COMPAT, 'UTF-8')));
                        if (isset($givenNames[$otherLocal]) && !empty($givenNames[$otherLocal])) {
                            $nameNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'given_name', htmlspecialchars($givenNames[$otherLocal], ENT_COMPAT, 'UTF-8')));
                        }

                        $altNameNode->appendChild($nameNode);
                    }
                }
            }

            $contributorsNode->appendChild($personNameNode);
            $isFirst = false;
        }
      
        return $contributorsNode;
    }

    /**
     * Append the contributor roles (Crossref vocabulary) and CRediT roles.
     */
    public function appendRoleNodes(DOMDocument $doc, DOMElement $parentNode, Author $author): void
    {
        /** @var CrossrefExportDeployment $deployment */
        $deployment = $this->getDeployment();

        foreach ($author->getContributorRoleIdentifiers() as $roleIdentifier) {
            $roleNode = $doc->createElementNS($deployment->getNamespace(), 'role');
            $roleIdentifier = strtolower(str_replace('_', '-', $roleIdentifier));
            $roleNode->setAttribute('type', $roleIdentifier);
            $roleNode->setAttribute('vocab', 'crossref');
            $parentNode->appendChild($roleNode);
        }
        foreach ($author->getCreditRoles() as $creditRole) {
            $roleNode = $doc->createElementNS($deployment->getNamespace(), 'role');
            $roleNode->setAttribute('type', basename($creditRole['role']));
            $roleNode->setAttribute('vocab', 'credit');
            $parentNode->appendChild($roleNode);
        }
    }

    /**
     * Append an affiliations node
     */
    public function appendAffiliationsNode(DOMDocument $doc, DOMElement $parentNode, Author $author, string $locale): void
    {
        /** @var CrossrefExportDeployment $deployment */
        $deployment = $this->getDeployment();

        $affiliationsNode = null;
        foreach ($author->getAffiliations() as $affiliation) {
            $institutionName = $affiliation->getLocalizedName($locale);
            if (trim($institutionName ?? '') === '') {
                continue;
            }
            if ($affiliationsNode === null) {
                $affiliationsNode = $doc->createElementNS($deployment->getNamespace(), 'affiliations');
            }
            $institutionNode = $doc->createElementNS($deployment->getNamespace(), 'institution');
            $institutionNode->appendChild(
                $doc->createElementNS($deployment->getNamespace(), 'institution_name', htmlspecialchars($institutionName, ENT_COMPAT, 'UTF-8'))
            );
            if ($rorId = $affiliation->getRor()) {
                $institutionIdNode = $doc->createElementNS($deployment->getNamespace(), 'institution_id', $rorId);
                $institutionIdNode->setAttribute('type', 'ror');
                $institutionNode->appendChild($institutionIdNode);
            }
            $affiliationsNode->appendChild($institutionNode);
        }
        if ($affiliationsNode) {
            $parentNode->appendChild($affiliationsNode);
        }
    }

    /**
     * Append jats:abstract node
     */
    public function appendAbstractNode(DOMDocument $doc, DOMElement $parentNode, Publication $publication): void
    {
        /** @var CrossrefExportDeployment $deployment */
        $deployment = $this->getDeployment();

        $abstracts = $publication->getData('abstract') ?: [];
        foreach ($abstracts as $lang => $abstract) {
            $abstractNode = $doc->createElementNS($deployment->getJATSNamespace(), 'jats:abstract');
            $abstractNode->setAttributeNS($deployment->getXMLNamespace(), 'xml:lang', LocaleConversion::toBcp47($lang));
            $this->appendJatsContent($doc, $abstractNode, (string) $abstract);
            if ($abstractNode->hasChildNodes()) {
                $parentNode->appendChild($abstractNode);
            }
        }
    }

    /**
     * Append ai:program (AccessIndicators) node, that contains the license URL
     */
    public function appendProgramNode(DOMDocument $doc, DOMElement $parentNode, Publication $publication): void
    {
        /** @var CrossrefExportDeployment $deployment */
        $deployment = $this->getDeployment();

        if ($publication->getData('licenseUrl')) {
            $licenseNode = $doc->createElementNS($deployment->getAINamespace(), 'ai:program');
            $licenseNode->setAttribute('name', 'AccessIndicators');
            $licenseNode->appendChild($node = $doc->createElementNS($deployment->getAINamespace(), 'ai:license_ref', htmlspecialchars($publication->getData('licenseUrl'), ENT_COMPAT, 'UTF-8')));
            $parentNode->appendChild($licenseNode);
        }
    }

    /**
     * Append fr:program (FundRef) node with funding information
     */
    public function appendFundrefNode(DOMDocument $doc, DOMElement $parentNode, Submission $submission): void
    {
        /** @var CrossrefExportDeployment $deployment */
        $deployment = $this->getDeployment();

        $funders = $submission->getData('funders');

        if ($funders->isEmpty()) {
            return;
        }

        $locale = $submission->getData('locale');

        $programNode = $doc->createElementNS($deployment->getFundrefNamespace(), 'fr:program');
        $programNode->setAttribute('name', 'fundref');

        foreach ($funders as $funder) {
            $groupNode = $doc->createElementNS($deployment->getFundrefNamespace(), 'fr:assertion');
            $groupNode->setAttribute('name', 'fundgroup');

            $funderName = $funder->getLocalizedData('name', $locale);

            $rorNode = null;
            if (!empty($funder->ror)) {
                $rorNode = $doc->createElementNS($deployment->getFundrefNamespace(), 'fr:assertion', $funder->ror);
                $rorNode->setAttribute('name', 'ror');
            }

            if (!empty($funderName)) {
                $funderNameNode = $doc->createElementNS($deployment->getFundrefNamespace(), 'fr:assertion', htmlspecialchars($funderName, ENT_COMPAT, 'UTF-8'));
                $funderNameNode->setAttribute('name', 'funder_name');
                if ($rorNode) {
                    $funderNameNode->appendChild($rorNode);
                }
                $groupNode->appendChild($funderNameNode);
            } elseif ($rorNode) {
                $groupNode->appendChild($rorNode);
            }

            if (!empty($funder->grants)) {
                foreach ($funder->grants as $grant) {
                    $awardNode = null;
                    if (!empty($grant['grantNumber'])) {
                        $awardNode = $doc->createElementNS($deployment->getFundrefNamespace(), 'fr:assertion', htmlspecialchars($grant['grantNumber'], ENT_COMPAT, 'UTF-8'));
                        $awardNode->setAttribute('name', 'award_number');
                    }

                    if (!empty($grant['grantDoi'])) {
                        $grantDoiNode = $doc->createElementNS($deployment->getFundrefNamespace(), 'fr:assertion', htmlspecialchars($grant['grantDoi'], ENT_COMPAT, 'UTF-8'));
                        $grantDoiNode->setAttribute('name', 'grant_doi');

                        if ($awardNode) {
                            $grantDoiNode->appendChild($awardNode);
                        }
                        
                        $groupNode->appendChild($grantDoiNode);

                    } elseif ($awardNode) {
                        $groupNode->appendChild($awardNode);
                    }
                }
            }

            if ($groupNode->hasChildNodes()) {
                $programNode->appendChild($groupNode);
            }

        }

        if ($programNode->hasChildNodes()) {
            $parentNode->appendChild($programNode);
        }

    }

    /**
     * Append the collection node 'collection property="crawler-based"' to the doi data node.
     */
    public function appendAsCrawledCollectionNodes(DOMDocument $doc, DOMElement $doiDataNode, Publication $publication, Submission $submission, array $galleys): void
    {
        /** @var CrossrefExportDeployment $deployment */
        $deployment = $this->getDeployment();
        $context = $deployment->getContext();
        $request = Application::get()->getRequest();
        $dispatcher = $this->_getDispatcher($request);

        if (empty($galleys)) {
            $crawlerBasedCollectionNode = $doc->createElementNS($deployment->getNamespace(), 'collection');
            $crawlerBasedCollectionNode->setAttribute('property', 'crawler-based');
            $doiDataNode->appendChild($crawlerBasedCollectionNode);
        }
        foreach ($galleys as $galley) {
            if ($context->getData(Context::SETTING_DOI_VERSIONING)) {
                $resourceURL = $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $context->getPath(), 'article', 'download', [$publication->getData('urlPath') ?? $submission->getId(), 'version', $publication->getId(), $galley->getBestGalleyId()], null, null, true, '');
            } else {
                $resourceURL = $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $context->getPath(), 'article', 'download', [$publication->getData('urlPath') ?? $submission->getId(), $galley->getBestGalleyId()], null, null, true, '');
            }
            // iParadigms crawler based collection element
            $crawlerBasedCollectionNode = $doc->createElementNS($deployment->getNamespace(), 'collection');
            $crawlerBasedCollectionNode->setAttribute('property', 'crawler-based');
            $iParadigmsItemNode = $doc->createElementNS($deployment->getNamespace(), 'item');
            $iParadigmsItemNode->setAttribute('crawler', 'iParadigms');
            $iParadigmsItemNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'resource', $resourceURL));
            $crawlerBasedCollectionNode->appendChild($iParadigmsItemNode);
            $doiDataNode->appendChild($crawlerBasedCollectionNode);
        }
    }

    /**
     * Append the collection node 'collection property="text-mining"' to the doi data node.
     */
    public function appendTextMiningCollectionNodes(DOMDocument $doc, DOMElement $doiDataNode, Publication $publication, Submission $submission, array $galleys): void
    {
        /** @var CrossrefExportDeployment $deployment */
        $deployment = $this->getDeployment();
        $context = $deployment->getContext();
        $request = Application::get()->getRequest();
        $dispatcher = $this->_getDispatcher($request);

        // Check if there is at least one galley that is NOT audio or video
        $hasTextMiningCandidate = false;
        foreach ($galleys as $galley) {
            $fileType = $galley->getFileType();
            if (!$galley->getData('urlRemote') && strpos($fileType, 'audio') === false && strpos($fileType, 'video') === false) {
                $hasTextMiningCandidate = true;
                break;
            }
        }

        // If all galleys are audio/video, skip adding the text-mining node
        if (!$hasTextMiningCandidate) {
            return;
        }

        // start of the text-mining collection element
        $textMiningCollectionNode = $doc->createElementNS($deployment->getNamespace(), 'collection');
        $textMiningCollectionNode->setAttribute('property', 'text-mining');
        foreach ($galleys as $galley) {
            $fileType = $galley->getFileType();
            if ($context->getData(Context::SETTING_DOI_VERSIONING)) {
                $resourceURL = $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $context->getPath(), 'article', 'download', [$publication->getData('urlPath') ?? $submission->getId(), 'version', $publication->getId(), $galley->getBestGalleyId()], null, null, true, '');
            } else {
                $resourceURL = $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $context->getPath(), 'article', 'download', [$publication->getData('urlPath') ?? $submission->getId(), $galley->getBestGalleyId()], null, null, true, '');
            }
            // add only non-audio/video galleys to text-mining
            if (strpos($fileType, 'audio') === false && strpos($fileType, 'video') === false) {
                $textMiningItemNode = $doc->createElementNS($deployment->getNamespace(), 'item');
                $resourceNode = $doc->createElementNS($deployment->getNamespace(), 'resource', $resourceURL);

                if (!$galley->getData('urlRemote')) {
                    $resourceNode->setAttribute('mime_type', $galley->getFileType());
                }

                $textMiningItemNode->appendChild($resourceNode);
                $textMiningCollectionNode->appendChild($textMiningItemNode);
            }
        }
        $doiDataNode->appendChild($textMiningCollectionNode);
    }

    /**
     * Append citation list node.
     */
    public function appendCitationListNode(DOMDocument $doc, DOMElement $parentNode, Publication $publication): void
    {
        /** @var CrossrefExportDeployment $deployment */
        $deployment = $this->getDeployment();

        $citations = $publication->getData('citations');
        if ($citations->isNotEmpty()) {
            $citationListNode = $doc->createElementNS($deployment->getNamespace(), 'citation_list');
            foreach ($citations as $citation) {
                /** @var Citation $citation */
                $rawCitation = strip_tags($citation->getRawCitation());
                if (!empty($rawCitation)) {
                    $citationNode = $doc->createElementNS($deployment->getNamespace(), 'citation');
                    $citationNode->setAttribute('key', $citation->getId());
                    // Crossref uses a given DOI without matching, so the other metadata lets others verify it
                    $this->appendStructuredCitationElements($doc, $citationNode, $citation);
                    $node = $doc->createElementNS($deployment->getNamespace(), 'unstructured_citation');
                    $node->appendChild($doc->createTextNode($rawCitation));
                    $citationNode->appendChild($node);
                    $citationListNode->appendChild($citationNode);
                }
            }
            $parentNode->appendChild($citationListNode);
        }
    }

    /**
     * Append structured citation elements
     */
    public function appendStructuredCitationElements(DOMDocument $doc, DOMElement $parentNode, Citation $citation): void
    {
        /** @var CrossrefExportDeployment $deployment */
        $deployment = $this->getDeployment();

        $issn = strtoupper(trim((string) $citation->getData('sourceIssn')));
        if (preg_match('/^\d{4}-?\d{3}[\dX]$/', $issn)) {
            $issnNode = $doc->createElementNS($deployment->getNamespace(), 'issn');
            $issnNode->appendChild($doc->createTextNode($issn));
            $parentNode->appendChild($issnNode);
        }
        if (
            ($citation->getData('sourceType') == CitationSourceType::JOURNAL->value && $journalTitle = $citation->getData('sourceName')) ||
            ($citation->getData('type') == CitationSourceType::JOURNAL->value && $journalTitle = $citation->getData('title'))
        ) {
            $journalTitleNode = $doc->createElementNS($deployment->getNamespace(), 'journal_title');
            $journalTitleNode->appendChild($doc->createTextNode($journalTitle));
            $parentNode->appendChild($journalTitleNode);
        }
        if ($authors = $citation->getData('authors')) {
            $firstAuthorNames = ($authors[0]['givenName'] ?? '') ? [$authors[0]['givenName']] : [];
            if ($authors[0]['familyName'] ?? '') {
                $firstAuthorNames[] = $authors[0]['familyName'];
            }
            if (!empty($firstAuthorNames)) {
                $firstAuthorName = implode(' ', $firstAuthorNames);
                $authorNode = $doc->createElementNS($deployment->getNamespace(), 'author');
                $authorNode->appendChild($doc->createTextNode($firstAuthorName));
                $parentNode->appendChild($authorNode);
            }
        }
        $volume = (string) $citation->getData('volume');
        if ($this->isValidCitationField($volume)) {
            $volumeNode = $doc->createElementNS($deployment->getNamespace(), 'volume');
            $volumeNode->appendChild($doc->createTextNode($volume));
            $parentNode->appendChild($volumeNode);
        }
        $issue = (string) $citation->getData('issue');
        if ($this->isValidCitationField($issue)) {
            $issueNode = $doc->createElementNS($deployment->getNamespace(), 'issue');
            $issueNode->appendChild($doc->createTextNode($issue));
            $parentNode->appendChild($issueNode);
        }
        $firstPage = (string) $citation->getData('firstPage');
        if ($this->isValidCitationField($firstPage)) {
            $firstPageNode = $doc->createElementNS($deployment->getNamespace(), 'first_page');
            $firstPageNode->appendChild($doc->createTextNode($firstPage));
            $parentNode->appendChild($firstPageNode);
        }
        if ($date = $citation->getData('date')) {
            $dateParsed = Carbon::parse($date);
            $cYearNode = $doc->createElementNS($deployment->getNamespace(), 'cYear', $dateParsed->year);
            $parentNode->appendChild($cYearNode);
        }
        if ($doi = $citation->getData('doi')) {
            $doiNode = $doc->createElementNS($deployment->getNamespace(), 'doi');
            $doiNode->appendChild($doc->createTextNode($doi));
            $parentNode->appendChild($doiNode);
        }
        if (
            ($citation->getData('sourceType') == CitationSourceType::BOOK_SERIES->value && $seriesTitle = $citation->getData('sourceName')) ||
            ($citation->getData('type') == CitationType::BOOK_SERIES->value && $seriesTitle = $citation->getData('title'))
        ) {
            $seriesTitleNode = $doc->createElementNS($deployment->getNamespace(), 'series_title');
            $seriesTitleNode->appendChild($doc->createTextNode($seriesTitle));
            $parentNode->appendChild($seriesTitleNode);
        }
        if (
            ($citation->getData('type') == CitationType::BOOK->value || $citation->getData('type') == CitationType::MONOGRAPH->value) &&
            $volumeTitle = $citation->getData('title')
        ) {
            $volumeTitleNode = $doc->createElementNS($deployment->getNamespace(), 'volume_title');
            $volumeTitleNode->appendChild($doc->createTextNode($volumeTitle));
            $parentNode->appendChild($volumeTitleNode);
        }
        if ($citation->getData('type') == CitationType::JOURNAL_ARTICLE->value && $articleTitle = $citation->getData('title')) {
            $articleTitleNode = $doc->createElementNS($deployment->getNamespace(), 'article_title');
            $articleTitleNode->appendChild($doc->createTextNode($articleTitle));
            $parentNode->appendChild($articleTitleNode);
        }
    }

    /**
     * Whether the Crossref schema accepts the value as volume, issue or first page of a citation
     */
    protected function isValidCitationField(string $value): bool
    {
        return trim($value) !== '' && mb_strlen($value) <= 32;
    }

    /**
     * Create and return component list node 'component_list'.
     */
    public function createComponentListNode(DOMDocument $doc, Publication $publication, Submission $submission, array $componentGalleys): DOMElement
    {
        /** @var CrossrefExportDeployment $deployment */
        $deployment = $this->getDeployment();
        $context = $deployment->getContext();
        $request = Application::get()->getRequest();
        $dispatcher = $this->_getDispatcher($request);

        // Create the base node
        $componentListNode = $doc->createElementNS($deployment->getNamespace(), 'component_list');
        // Add a component node for each supplementary file galley.
        foreach ($componentGalleys as $componentGalley) {
            $componentFile = $componentGalley->getFile();
            $componentNode = $doc->createElementNS($deployment->getNamespace(), 'component');
            $componentNode->setAttribute('parent_relation', 'isPartOf');
            /* Titles */
            $componentFileTitle = $componentFile->getData('name', $componentGalley->getLocale());
            if (!empty($componentFileTitle)) {
                $titlesNode = $doc->createElementNS($deployment->getNamespace(), 'titles');
                $titlesNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'title', htmlspecialchars($componentFileTitle, ENT_COMPAT, 'UTF-8')));
                $componentNode->appendChild($titlesNode);
            }
            // DOI data node
            $resourceURL = $dispatcher->url(
                $request,
                PKPApplication::ROUTE_PAGE,
                $context->getPath(),
                'article',
                'download',
                [$publication->getData('urlPath') ?? $submission->getId(), $componentGalley->getBestGalleyId()],
                null,
                null,
                true,
                ''
            );
            $componentNode->appendChild($this->createDOIDataNode($doc, $componentGalley->getStoredPubId('doi'), $resourceURL));
            $componentListNode->appendChild($componentNode);
        }
        return $componentListNode;
    }

    /**
     * Create crossmark update field, used to register the update of the previous version
     */
    public function appendCrossmarkNode(DOMDocument $doc, DOMElement $parentNode, array $versionsDois, Publication $publication, Submission $submission): void
    {
        /** @var CrossrefExportDeployment $deployment */
        $deployment = $this->getDeployment();
        $context = $deployment->getContext();
        $plugin = $deployment->getPlugin();

        $crossmarkNode = $doc->createElementNS($deployment->getNamespace(), 'crossmark');
        // crossmark_policy
        $updatePolicyDoi = $plugin->getSetting($context->getId(), 'updatePolicyDoi');
        $crossmarkNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'crossmark_policy', htmlspecialchars($updatePolicyDoi, ENT_COMPAT, 'UTF-8')));
        // updates
        // In-situ: only relevant when crossmark is enabled — another published version shares this DOI
        // (no-DOI-versioning case, or minor versions within a major when DOI versioning is on)
        $isInSitu = $plugin->getSetting($context->getId(), 'crossmark') &&
            Repo::publication()->getCollector()
                ->filterBySubmissionIds([$publication->getData('submissionId')])
                ->filterByDoiIds([$publication->getData('doiId')])
                ->filterByStatus([PKPPublication::STATUS_PUBLISHED])
                ->getMany()
                ->contains(fn($p) => $p->getId() !== $publication->getId());

        $updateDois = $isInSitu
            ? array_merge([$publication->getDoi()], $versionsDois)
            : $versionsDois;

        if (!empty($updateDois)) {
            $updatesNode = $doc->createElementNS($deployment->getNamespace(), 'updates');
            foreach ($updateDois as $updateDoi) {
                $updateNode = $doc->createElementNS($deployment->getNamespace(), 'update', htmlspecialchars($updateDoi, ENT_COMPAT, 'UTF-8'));
                $updateNode->setAttribute('type', $publication->getData('updateType'));
                $updateNode->setAttribute('date', $publication->getData('datePublished'));
                $updatesNode->appendChild($updateNode);
            }
            $crossmarkNode->appendChild($updatesNode);
        }

        // custom_metadata
        // it is needed for the funding information, so that funding plugin does not need to add it
        // add assertion for published date, so that custom_metadata is never empty
        $customMetadataNode = $doc->createElementNS($deployment->getNamespace(), 'custom_metadata');
        $assertionPublishedNode = $doc->createElementNS($deployment->getNamespace(), 'assertion', $publication->getData('datePublished'));
        $assertionPublishedNode->setAttribute('name', 'published');
        $assertionPublishedNode->setAttribute('label', 'Published');
        $assertionPublishedNode->setAttribute('group_name', 'publication_history');
        $assertionPublishedNode->setAttribute('group_label', 'Publication History');
        $customMetadataNode->appendChild($assertionPublishedNode);

        // funding statement
        $fundingStatement = $publication->getData('fundingStatement', $publication->getData('locale'));
        if (!empty($fundingStatement)) {
            $assertionFundingStatementNode = $doc->createElementNS($deployment->getNamespace(), 'assertion', htmlspecialchars(strip_tags($fundingStatement), ENT_COMPAT, 'UTF-8'));
            $assertionFundingStatementNode->setAttribute('name', 'funding_statement');
            $assertionFundingStatementNode->setAttribute('label', 'Funding Statement');
            $assertionFundingStatementNode->setAttribute('group_name', 'funding_information');
            $assertionFundingStatementNode->setAttribute('group_label', 'Funding Information');
            $customMetadataNode->appendChild($assertionFundingStatementNode);
        }

        $this->appendReviewAssertions($doc, $customMetadataNode, $publication, $submission);

        // fr:program (FundRef)
        $this->appendFundrefNode($doc, $customMetadataNode, $submission);

        // ai:program (AccessIndicators) element, that contains the license URL
        $this->appendProgramNode($doc, $customMetadataNode, $publication);

        $crossmarkNode->appendChild($customMetadataNode);
        $parentNode->appendChild($crossmarkNode);
    }

    /**
     * Whether the crossmark element is used: Crossmark enabled, or DOI versioning, whose version updates are in it
     */
    protected function usesCrossmark(): bool
    {
        /** @var CrossrefExportDeployment $deployment */
        $deployment = $this->getDeployment();
        $context = $deployment->getContext();
        return $context->getData(Context::SETTING_DOI_VERSIONING) || $deployment->getPlugin()->getSetting($context->getId(), 'crossmark');
    }

    /**
     * Load the reviews to list in the Crossmark of the given submissions.
     *
     * Only reviews whose DOI can be deposited, so that the links resolve.
     *
     * @param Submission[] $submissions
     */
    public function loadCrossmarkReviews(array $submissions): void
    {
        $this->crossmarkReviews = [];
        $context = $this->getDeployment()->getContext();
        if (empty($submissions) || !$context->isDoiTypeEnabled(Repo::doi()::TYPE_PEER_REVIEW)) {
            return;
        }
        $submissionIds = array_map(fn (Submission $submission) => $submission->getId(), $submissions);

        $depositableReviewIds = Repo::reviewAssignment()->getExportableDOIsPeerReviewIds(
            $context->getId(),
            (bool) $context->getData(Context::SETTING_DOI_VERSIONING),
            $submissionIds
        );
        if (empty($depositableReviewIds)) {
            return;
        }

        $reviewAssignments = Repo::reviewAssignment()->getCollector()
            ->filterBySubmissionIds($submissionIds)
            ->filterByIsConfirmedByEditor(true)
            ->filterByIsPubliclyVisible(true)
            ->getMany()
            ->collect()
            ->filter(fn (ReviewAssignment $reviewAssignment) => in_array($reviewAssignment->getId(), $depositableReviewIds))
            ->values();

        /** @var ReviewRoundDAO $reviewRoundDao */
        $reviewRoundDao = DAORegistry::getDAO('ReviewRoundDAO');
        $publicationIdsByRound = collect($reviewRoundDao->getByReviewRoundIds(
            $reviewAssignments->map(fn (ReviewAssignment $reviewAssignment) => $reviewAssignment->getReviewRoundId())->unique()->all()
        )->toArray())
            ->mapWithKeys(fn ($reviewRound) => [$reviewRound->getId() => $reviewRound->getPublicationId()]);

        $openReviewerIds = $reviewAssignments
            ->filter(fn (ReviewAssignment $reviewAssignment) => $reviewAssignment->getReviewMethod() === ReviewAssignment::SUBMISSION_REVIEW_METHOD_OPEN)
            ->map(fn (ReviewAssignment $reviewAssignment) => $reviewAssignment->getReviewerId())
            ->unique()
            ->all();
        $reviewers = empty($openReviewerIds)
            ? collect()
            : Repo::user()->getCollector()
                ->filterByUserIds($openReviewerIds)
                ->filterByStatus(UserCollector::STATUS_ALL)
                ->getMany()
                ->collect()
                ->keyBy(fn ($user) => $user->getId());

        $recommendationTypes = ReviewerRecommendation::query()
            ->withContextId($context->getId())
            ->get()
            ->mapWithKeys(fn (ReviewerRecommendation $recommendation) => [$recommendation->getKey() => (int) $recommendation->type]);

        $submissionsById = collect($submissions)->keyBy(fn (Submission $submission) => $submission->getId());
        foreach ($reviewAssignments as $reviewAssignment) {
            $doiUrl = $reviewAssignment->getData('doiObject')?->getResolvingUrl();
            $publicationId = $publicationIdsByRound->get($reviewAssignment->getReviewRoundId());
            $submission = $submissionsById->get($reviewAssignment->getSubmissionId());
            $reviewPublication = $submission?->getData('publications')->first(fn (Publication $p) => $p->getId() === $publicationId);
            if (!$doiUrl || !$submission || !$reviewPublication) {
                continue;
            }

            $this->crossmarkReviews[$submission->getId()][] = [
                'reviewerId' => $reviewAssignment->getReviewerId(),
                'publicationId' => $publicationId,
                'dateCompleted' => $reviewAssignment->getDateCompleted(),
                'assertionName' => 'review-report-' . $reviewAssignment->getId(),
                'doiUrl' => $doiUrl,
                'value' => $this->getReviewAssertionValue(
                    $reviewAssignment,
                    $reviewPublication,
                    $reviewers->get($reviewAssignment->getReviewerId()),
                    $recommendationTypes->get($reviewAssignment->getReviewerRecommendationId()),
                    $doiUrl,
                    $submission->getData('locale')
                ),
            ];
        }
    }

    /**
     * Get the value of a review assertion: "<version>, <recommendation>, <reviewer name>, <date completed>, <DOI URL>".
     *
     * The reviewer name is only included for the open review method.
     */
    public function getReviewAssertionValue(ReviewAssignment $reviewAssignment, Publication $reviewPublication, ?User $reviewer, ?int $recommendationType, string $doiUrl, string $locale): string
    {
        $versionStage = $reviewPublication->getData('versionStage');
        $isOpenReview = $reviewAssignment->getReviewMethod() === ReviewAssignment::SUBMISSION_REVIEW_METHOD_OPEN;
        // Crossmark labels are in English, as are the other labels here
        $recommendationTypeLabels = Repo::reviewerRecommendation()->getRecommendationTypeLabels('en');

        return implode(', ', array_filter([
            $versionStage ? "{$versionStage} {$reviewPublication->getData('versionMajor')}.{$reviewPublication->getData('versionMinor')}" : null,
            $recommendationTypeLabels[$recommendationType] ?? null,
            $isOpenReview ? $reviewer?->getFullName(false, false, $locale) : null,
            Carbon::parse($reviewAssignment->getDateCompleted())->format('Y-m-d'),
            $doiUrl,
        ]));
    }

    /**
     * Append the peer review assertions: a link to the peer review record and
     * the latest review of each reviewer up to the given publication.
     *
     * Earlier versions are included because a version is often not reviewed itself,
     * e.g. a VoR is accepted based on the reviews of the PMUR.
     */
    public function appendReviewAssertions(DOMDocument $doc, DOMElement $customMetadataNode, Publication $publication, Submission $submission): void
    {
        $reviews = $this->crossmarkReviews[$submission->getId()] ?? [];
        if (empty($reviews)) {
            return;
        }

        // Positions in version order, see Collector::orderByVersion()
        $positions = [];
        foreach ($submission->getData('publications') as $submissionPublication) {
            $positions[$submissionPublication->getId()] = count($positions);
        }
        $publicationPosition = $positions[$publication->getId()] ?? null;
        if ($publicationPosition === null) {
            return;
        }

        $latestReviews = collect($reviews)
            ->filter(fn (array $review) => isset($positions[$review['publicationId']]) && $positions[$review['publicationId']] <= $publicationPosition)
            ->sort(fn (array $a, array $b) => [$positions[$a['publicationId']], $a['dateCompleted']] <=> [$positions[$b['publicationId']], $b['dateCompleted']])
            // keyBy keeps the last, i.e. the latest review of each reviewer
            ->keyBy('reviewerId')
            ->sort(fn (array $a, array $b) => [$positions[$b['publicationId']], $b['dateCompleted']] <=> [$positions[$a['publicationId']], $a['dateCompleted']]);
        if ($latestReviews->isEmpty()) {
            return;
        }

        /** @var CrossrefExportDeployment $deployment */
        $deployment = $this->getDeployment();
        $context = $deployment->getContext();
        $request = Application::get()->getRequest();
        // getBestId(): ArticleHandler redirects a non-current urlPath and drops the tab query parameter
        $peerReviewRecordUrl = $this->_getDispatcher($request)->url(
            $request,
            PKPApplication::ROUTE_PAGE,
            $context->getPath(),
            'article',
            'view',
            $context->getData(Context::SETTING_DOI_VERSIONING)
                ? [$submission->getBestId(), 'version', $publication->getId()]
                : [$submission->getBestId()],
            ['tab' => 'peer-review-record'],
            null,
            true,
            ''
        );

        $order = 0;
        $appendAssertion = function (string $name, string $label, string $href, string $value) use ($doc, $customMetadataNode, $deployment, &$order) {
            $assertionNode = $doc->createElementNS($deployment->getNamespace(), 'assertion', htmlspecialchars($value, ENT_COMPAT, 'UTF-8'));
            $assertionNode->setAttribute('name', $name);
            $assertionNode->setAttribute('label', $label);
            $assertionNode->setAttribute('group_name', 'article-reports');
            $assertionNode->setAttribute('group_label', 'Latest Review of Each Reviewer');
            $assertionNode->setAttribute('order', (string) $order++);
            $assertionNode->setAttribute('href', $href);
            $customMetadataNode->appendChild($assertionNode);
        };

        $appendAssertion('peer-review-record', 'Peer Review Record', $peerReviewRecordUrl, $peerReviewRecordUrl);
        foreach ($latestReviews as $review) {
            $appendAssertion($review['assertionName'], 'Review Report', $review['doiUrl'], $review['value']);
        }
    }

    /**
     * Create relationships to previous versions and to cited data citations
     */
    public function appendRelationships(DOMDocument $doc, DOMElement $parentNode, array $versionsDois, Publication $publication): void
    {
        /** @var CrossrefExportDeployment $deployment */
        $deployment = $this->getDeployment();

        $programNode = $doc->createElementNS($deployment->getRelNamespace(), 'rel:program');

        foreach ($versionsDois as $versionDoi) {
            $relatedItemNode = $doc->createElementNS($deployment->getRelNamespace(), 'rel:related_item');
            $intraWorkRel = $doc->createElementNS($deployment->getRelNamespace(), 'rel:intra_work_relation', htmlspecialchars($versionDoi, ENT_COMPAT, 'UTF-8'));
            $intraWorkRel->setAttribute('relationship-type', 'isVersionOf');
            $intraWorkRel->setAttribute('identifier-type', 'doi');
            $relatedItemNode->appendChild($intraWorkRel);
            $programNode->appendChild($relatedItemNode);
        }

        foreach ($publication->getData('dataCitations') ?? [] as $dataCitation) {
            $relatedItemNode = $this->createDataCitationRelatedItemNode($doc, $dataCitation);
            if ($relatedItemNode) {
                $programNode->appendChild($relatedItemNode);
            }
        }

        if ($programNode->hasChildNodes()) {
            $parentNode->appendChild($programNode);
        }
    }

    /**
     * Create a rel:related_item node for a data citation
     * 
     * @param DOMDocument $doc
     * @param DataCitation $dataCitation
     * 
     * @return DOMElement|null
     *
     */
    public function createDataCitationRelatedItemNode(DOMDocument $doc, DataCitation $dataCitation): ?DOMElement
    {
        /** @var CrossrefExportDeployment $deployment */
        $deployment = $this->getDeployment();

        // Only include data citations that have an identifier (DOI, URL, etc.) and a relationship type
        if (($identifier = $dataCitation->getAttribute('identifier')) && ($identifierType = $dataCitation->getAttribute('identifierType'))) {
            $identifierType = strtolower($identifierType);
        } elseif ($identifier = $dataCitation->getAttribute('url')) {
            $identifierType = 'uri';
        } else {
            return null;
        }

        // Mapping based on JATS4R recommendation (https://jats4r.niso.org/data-citations)
        $relationshipTypeMapping = [
            'supporting' => 'references',
            'generated' => 'isSupplementedBy',
            'analyzed' => 'references',
            'non-analyzed' => 'references',
        ];
        $relationshipType = $relationshipTypeMapping[$dataCitation->getAttribute('relationshipType')] ?? 'references';

        $relatedItemNode = $doc->createElementNS($deployment->getRelNamespace(), 'rel:related_item');
        if ($title = $dataCitation->getAttribute('title')) {
            $descriptionNode = $doc->createElementNS($deployment->getRelNamespace(), 'rel:description', htmlspecialchars($title, ENT_COMPAT, 'UTF-8'));
            $relatedItemNode->appendChild($descriptionNode);
        }
        $interWorkRel = $doc->createElementNS($deployment->getRelNamespace(), 'rel:inter_work_relation', htmlspecialchars($identifier, ENT_COMPAT, 'UTF-8'));
        $interWorkRel->setAttribute('relationship-type', $relationshipType);
        $interWorkRel->setAttribute('identifier-type', $identifierType);
        $relatedItemNode->appendChild($interWorkRel);

        return $relatedItemNode;
    }
}
