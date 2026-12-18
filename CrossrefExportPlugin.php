<?php

/**
 * @file plugins/generic/crossref/CrossrefExportPlugin.php
 *
 * Copyright (c) 2014-2026 Simon Fraser University
 * Copyright (c) 2003-2026 John Willinsky
 * Distributed under The MIT License. For full terms see the file LICENSE.
 *
 * @class CrossrefExportPlugin
 *
 * @brief Crossref XML metadata export and deposit plugin.
 */

namespace APP\plugins\generic\crossref;

use APP\core\Application;
use APP\core\Request;
use APP\facades\Repo;
use APP\issue\Issue;
use APP\journal\Journal;
use APP\plugins\DOIPubIdExportPlugin;
use APP\submission\Submission;
use Exception;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TransferException;
use PKP\config\Config;
use PKP\doi\Doi;
use PKP\file\FileManager;
use PKP\file\TemporaryFileManager;
use PKP\plugins\Hook;
use PKP\submission\reviewAssignment\ReviewAssignment;

class CrossrefExportPlugin extends DOIPubIdExportPlugin
{
    // The status of the Crossref DOI.
    // any, notDeposited, and markedRegistered are reserved
    public const CROSSREF_STATUS_FAILED = 'failed';
    public const CROSSREF_API_DEPOSIT_OK = 200;
    public const CROSSREF_API_DEPOSIT_ERROR_UNAUTHORIZED = 401;
    public const CROSSREF_API_DEPOSIT_ERROR_FROM_CROSSREF = 403;
    public const CROSSREF_API_URL = 'https://api.crossref.org/v2/deposits';
    public const CROSSREF_API_URL_DEV = 'https://test.crossref.org/v2/deposits';
    public const CROSSREF_API_STATUS_URL = 'https://doi.crossref.org/servlet/submissionDownload';
    public const CROSSREF_API_STATUS_URL_DEV = 'https://test.crossref.org/servlet/submissionDownload';
    // The name of the setting used to save the registered DOI and the URL with the deposit status.
    public const CROSSREF_DEPOSIT_STATUS = 'depositStatus';

    public function __construct(protected CrossrefPlugin $agencyPlugin)
    {
        parent::__construct();
    }

    /**
     * @copydoc Plugin::getName()
     */
    public function getName()
    {
        return 'CrossrefExportPlugin';
    }

    /**
     * @copydoc Plugin::getDisplayName()
     */
    public function getDisplayName()
    {
        return __('plugins.importexport.crossref.displayName');
    }

    /**
     * @copydoc Plugin::getDescription()
     */
    public function getDescription()
    {
        return __('plugins.importexport.crossref.description');
    }

    /**
     * @copydoc PubObjectsExportPlugin::getSubmissionFilter()
     */
    public function getSubmissionFilter()
    {
        return 'article=>crossref-xml';
    }

    /**
     * @copydoc PubObjectsExportPlugin::getPeerReviewFilter()
     */
    public function getPeerReviewFilter(): string
    {
        return 'peerReview=>crossref-xml';
    }

    /**
     * @copydoc PubObjectsExportPlugin::getIssueFilter()
     */
    public function getIssueFilter()
    {
        return 'issue=>crossref-xml';
    }

    /**
     * @copydoc CrossrefPlugin::getSetting()
     */
    public function getSetting($contextId, $name)
    {
        return $this->agencyPlugin->getSetting($contextId, $name);
    }

    /**
     * @copydoc PubObjectsExportPlugin::getStatusMessage()
     */
    public function getStatusMessage(Request $request): ?string
    {
        // Application is set to sandbox mode and will not run the features of plugin
        if (Config::getVar('general', 'sandbox', false)) {
            error_log('Application is set to sandbox mode and will not have any interaction with crossref external service');
            return __('common.sandbox');
        }

        // if the failure occurred on request and the message was saved
        // return that message
        $articleId = $request->getUserVar('articleId');
        $article = Repo::submission()->get((int)$articleId);
        $failedMsg = $article->getData('doiObject')->getData($this->getFailedMsgSettingName());
        if (!empty($failedMsg)) {
            return $failedMsg;
        }

        $context = $request->getContext();

        $httpClient = Application::get()->getHttpClient();
        try {
            $response = $httpClient->request(
                'POST',
                $this->isTestMode($context) ? static::CROSSREF_API_STATUS_URL_DEV : static::CROSSREF_API_STATUS_URL,
                [
                    'form_params' => [
                        'doi_batch_id' => $request->getUserVar('batchId'),
                        'type' => 'result',
                        'usr' => $this->getSetting($context->getId(), 'username'),
                        'pwd' => $this->getSetting($context->getId(), 'password'),
                    ]
                ]
            );
        } catch (RequestException $e) {
            $returnMessage = $e->getMessage();
            if ($e->hasResponse()) {
                $returnMessage = $e->getResponse()->getBody() . ' (' . $e->getResponse()->getStatusCode() . ' ' . $e->getResponse()->getReasonPhrase() . ')';
            }
            return __('plugins.importexport.common.register.error.mdsError', ['param' => $returnMessage]);
        }

        return (string) $response->getBody();
    }

    /**
     * Get a list of additional setting names that should be stored with the objects.
     */
    public function getObjectAdditionalSettings(): array
    {
        return array_merge(parent::getObjectAdditionalSettings(), [
            $this->getDepositBatchIdSettingName(),
            $this->getFailedMsgSettingName(),
            $this->getSuccessMsgSettingName(),
        ]);
    }

    /**
     * @copydoc ImportExportPlugin::getPluginSettingsPrefix()
     */
    public function getPluginSettingsPrefix()
    {
        return 'crossrefplugin';
    }

    /**
     * @copydoc PubObjectsExportPlugin::getSettingsFormClassName()
     */
    public function getSettingsFormClassName(): string
    {
        throw new Exception('DOI settings no longer managed via plugin settings form.');
    }

    /**
     * @copydoc PubObjectsExportPlugin::getExportDeploymentClassName()
     */
    public function getExportDeploymentClassName()
    {
        return (string) \APP\plugins\generic\crossref\CrossrefExportDeployment::class;
    }

    // Settings and configuration methods

    /**
     * Get deposit batch ID setting name.
     * Note: Since 3.4 the separator is underscore (_) instead of double colon (::).
     */
    public function getDepositBatchIdSettingName(): string
    {
        return $this->getPluginSettingsPrefix() . '_batchId';
    }

    /**
     * Get success message setting name.
     */
    public function getSuccessMsgSettingName(): string
    {
        return $this->getPluginSettingsPrefix() . '_successMsg';
    }

    // Main export and deposit operations

    /**
     * Exports and deposits XML
     *
     * @param (Issue|Submission)[] $objects
    */
    public function exportAndDeposit(Journal $context, array $objects, string $filter, string &$responseMessage, ?bool $noValidation = null): bool
    {
        $fileManager = new FileManager();
        $resultErrors = [];

        assert($filter != null);
        // Errors occurred will be accessible via the status link
        // thus do not display all errors notifications (for every article),
        // just one general.
        // Warnings occurred when the registration was successful will however be
        // displayed for each article.
        $errorsOccurred = false;
        // The new Crossref deposit API expects one request per object.
        // On contrary the export supports bulk/batch object export, thus
        // also the filter expects an array of objects.
        // Thus the foreach loop, but every object will be in an one item array for
        // the export and filter to work.
        foreach ($objects as $object) {
            // Get the XML
            // Supply an exportErrors array because otherwise exportXML() will echo out export errors
            $exportErrors = [];
            $exportXml = $this->exportXML([$object], $filter, $context, $noValidation, $exportErrors);
            // Only schema validity errors (libxml XML_SCHEMAV_* codes) mean invalid XML; if the schema could not be loaded, let Crossref validate it
            $validityErrors = array_filter($exportErrors, fn (\LibXMLError $error) => $error->code >= 1800 && $error->code < 1900);
            if (!empty($validityErrors)) {
                $messages = array_unique(array_map(fn (\LibXMLError $error) => trim($error->message), $validityErrors));
                $failedMsg = __('plugins.importexport.crossref.export.error.validation') . PHP_EOL . implode(PHP_EOL, $messages);
                $this->updateDepositStatus($context, $object, Doi::STATUS_ERROR, null, $failedMsg);
                $resultErrors[] = [['plugins.importexport.crossref.export.error.validation']];
                continue;
            }
            // Do not register a DOI whose resource URL cannot be reached from the public internet
            // (e.g. base_url left at http://localhost/... on an installation that was set up locally)
            $nonPublicUrls = $this->getNonPublicResourceUrls($exportXml);
            if (!empty($nonPublicUrls)) {
                $failedMsg = __('plugins.importexport.crossref.export.error.nonPublicResourceUrl', ['urls' => implode(', ', $nonPublicUrls)]);
                $this->updateDepositStatus($context, $object, Doi::STATUS_ERROR, null, $failedMsg);
                $resultErrors[] = [['plugins.importexport.crossref.export.error.nonPublicResourceUrl', ['urls' => implode(', ', $nonPublicUrls)]]];
                continue;
            }
            // Write the XML to a file.
            // export file name example: crossref-20160723-160036-articles-1-1.xml
            $objectFileNamePart = $this->_getObjectFileNamePart($object);
            $exportFileName = $this->getExportFileName($this->getExportPath(), $objectFileNamePart, $context, '.xml');
            $fileManager->writeFile($exportFileName, $exportXml);
            // Deposit the XML file.
            $result = $this->depositXML($object, $context, $exportFileName);
            if (!$result) {
                $errorsOccurred = true;
            }
            // Warnings are returned as an array too, but the DOI is registered
            if (is_array($result) && !$this->isWarningResult($result)) {
                $resultErrors[] = $result;
            }
            // Remove all temporary files.
            $fileManager->deleteByPath($exportFileName);
        }
        // Prepare response message and return status
        if (empty($resultErrors)) {
            if ($errorsOccurred) {
                $responseMessage = 'plugins.importexport.crossref.register.error.mdsError';
                return false;
            } else {
                $responseMessage = $this->getDepositSuccessNotificationMessageKey();
                return true;
            }
        } else {
            $responseMessage = 'api.dois.400.depositFailed';
            return false;
        }
    }

    /**
     * Return the <resource> URLs in a deposit XML whose host is not reachable from the public internet:
     * localhost, *.localhost, *.local, *.test, *.internal, single-label host names,
     * and loopback, private, link-local or reserved IP addresses.
     *
     * @return string[]
     */
    public function getNonPublicResourceUrls(string $xml): array
    {
        $urls = [];
        if (!preg_match_all('#<(?:[A-Za-z0-9_]+:)?resource(?:\s[^>]*)?>([^<]+)</(?:[A-Za-z0-9_]+:)?resource>#', $xml, $matches)) {
            return $urls;
        }
        foreach ($matches[1] as $url) {
            $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_XML1, 'UTF-8'));
            $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[].'));
            if ($host === '') {
                $urls[] = $url;
                continue;
            }
            if (filter_var($host, FILTER_VALIDATE_IP)) {
                if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                    $urls[] = $url;
                }
                continue;
            }
            if ($host === 'localhost' || !str_contains($host, '.') || preg_match('/\.(localhost|local|test|internal|invalid|example|lan|home\.arpa)$/', $host)) {
                $urls[] = $url;
            }
        }
        return array_values(array_unique($urls));
    }

    /**
     * Exports and stores XML as a TemporaryFile
     *
     * @param (Issue|Submission)[] $objects
    */
    public function exportAsDownload(Journal $context, array $objects, string $filter, string $objectsFileNamePart, ?bool $noValidation = null, ?array &$exportErrors = null): ?int
    {
        $fileManager = new TemporaryFileManager();

        $exportErrors = [];
        $exportXml = $this->exportXML($objects, $filter, $context, $noValidation, $exportErrors);

        $exportFileName = $this->getExportFileName($this->getExportPath(), $objectsFileNamePart, $context, '.xml');

        $fileManager->writeFile($exportFileName, $exportXml);

        $user = Application::get()->getRequest()->getUser();

        return $fileManager->createTempFileFromExisting($exportFileName, $user->getId());
    }

    /**
     * @copydoc PubObjectsExportPlugin::exportXML()
     *
     * The Crossref 5.5.0 schema is XSD 1.1 and not supported in libxml. 
     * Therefore disable the local validation for now.
     * Crossref should be returning to XSD 1.0 in the future, so this is a temporary solution.
     */
    public function exportXML($objects, $filter, $context, $noValidation = null, &$outputErrors = null)
    {
        return parent::exportXML($objects, $filter, $context, true, $outputErrors);
    }

    /**
     * @param mixed $objects
     * @param Journal $context
     * @param string $filename Export XML filename
     *
     * @throws GuzzleException
     *
     * @see PubObjectsExportPlugin::depositXML()
     *
     * @hook crossrefexportplugin::deposited [[$this, $response->getBody(), $objects]]
     */
    public function depositXML($objects, $context, $filename)
    {
        // Application is set to sandbox mode and will not run the features of plugin
        if (Config::getVar('general', 'sandbox', false)) {
            error_log('Application is set to sandbox mode and will not have any interaction with crossref external service');
            return false;
        }

        $status = null;
        $msgSave = null;

        $httpClient = Application::get()->getHttpClient();
        assert(is_readable($filename));

        try {
            $response = $httpClient->request(
                'POST',
                $this->isTestMode($context) ? static::CROSSREF_API_URL_DEV : static::CROSSREF_API_URL,
                [
                    'multipart' => [
                        [
                            'name' => 'usr',
                            'contents' => $this->getSetting($context->getId(), 'username'),
                        ],
                        [
                            'name' => 'pwd',
                            'contents' => $this->getSetting($context->getId(), 'password'),
                        ],
                        [
                            'name' => 'operation',
                            'contents' => 'doMDUpload',
                        ],
                        [
                            'name' => 'mdFile',
                            'contents' => fopen($filename, 'r'),
                        ],
                    ]
                ]
            );
        } catch (TransferException $e) {
            $returnMessage = $e->getMessage();
            if ($e instanceof RequestException && $e->hasResponse()) {
                $eResponseBody = $e->getResponse()->getBody();
                $eStatusCode = $e->getResponse()->getStatusCode();
                if ($eStatusCode == static::CROSSREF_API_DEPOSIT_ERROR_FROM_CROSSREF) {
                    $xmlDoc = new \DOMDocument('1.0', 'utf-8');
                    $xmlDoc->loadXML($eResponseBody);
                    $batchIdNode = $xmlDoc->getElementsByTagName('batch_id')->item(0);
                    $msg = $xmlDoc->getElementsByTagName('msg')->item(0)->nodeValue;
                    $msgSave = $msg . PHP_EOL . $eResponseBody;
                    $status = Doi::STATUS_ERROR;
                    $this->updateDepositStatus($context, $objects, $status, $batchIdNode->nodeValue, $msgSave);
                    $returnMessage = $msg . ' (' . $eStatusCode . ' ' . $e->getResponse()->getReasonPhrase() . ')';
                } elseif ($eStatusCode == static::CROSSREF_API_DEPOSIT_ERROR_UNAUTHORIZED) {
                    if ($this->isTestMode($context)) {
                        $errorString = __('plugins.importexport.crossref.settings.form.testModeActive');
                    } else {
                        $errorString = __('plugins.importexport.crossref.export.error.unauthorized');
                    }
                    $returnMessage = $errorString . ' (' . $eStatusCode . ' ' . $e->getResponse()->getReasonPhrase() . ')';
                    $this->updateDepositStatus($context, $objects, Doi::STATUS_ERROR, null, $returnMessage);
                } else {
                    $returnMessage = $eResponseBody . ' (' . $eStatusCode . ' ' . $e->getResponse()->getReasonPhrase() . ')';
                    $this->updateDepositStatus($context, $objects, Doi::STATUS_ERROR, null, $returnMessage);
                }
            } else {
                // No answer from Crossref, so the status would stay "Submitted"
                $this->updateDepositStatus($context, $objects, Doi::STATUS_ERROR, null, $returnMessage);
            }
            return [['plugins.importexport.common.register.error.mdsError', $returnMessage]];
        }

        // Get DOMDocument from the response XML string
        $xmlDoc = new \DOMDocument('1.0', 'utf-8');
        $xmlDoc->loadXML($response->getBody());
        $batchIdNode = $xmlDoc->getElementsByTagName('batch_id')->item(0);
        $submissionIdNode = $xmlDoc->getElementsByTagName('submission_id')->item(0);
        $successMessage = __('plugins.generic.crossref.successMessage', ['submissionId' => $submissionIdNode->nodeValue]);

        // Get the DOI deposit status
        // If the deposit failed
        $failureCountNode = $xmlDoc->getElementsByTagName('failure_count')->item(0);
        $failureCount = (int) $failureCountNode->nodeValue;
        if ($failureCount > 0) {
            $status = Doi::STATUS_ERROR;
            $result = false;
            $msgs = array_map(fn (\DOMElement $msg) => trim($msg->nodeValue), iterator_to_array($xmlDoc->getElementsByTagName('msg')));
            $msgSave = trim(implode(PHP_EOL, array_unique(array_filter($msgs))) . PHP_EOL . $response->getBody());
        } else {
            // Deposit was received
            $status = Doi::STATUS_REGISTERED;
            $result = true;

            // If there were some warnings, display them
            $warningCountNode = $xmlDoc->getElementsByTagName('warning_count')->item(0);
            $warningCount = (int) $warningCountNode->nodeValue;
            if ($warningCount > 0) {
                $result = [['plugins.importexport.crossref.register.success.warning', htmlspecialchars($response->getBody())]];
                $successMessage .= PHP_EOL . __('plugins.importexport.crossref.register.success.warnings');
            }

            // A possibility for other plugins to work with the response
            Hook::run('crossrefexportplugin::deposited', [[$this, $response->getBody(), $objects]]);

            if ($objects instanceof Submission) {
                $this->agencyPlugin->getCitationDoiHandler()?->handleDepositResponse((string) $response->getBody(), $objects);
            }
        }

        // Update the status
        if ($status) {
            $this->updateDepositStatus($context, $objects, $status, $batchIdNode->nodeValue, $msgSave, $successMessage);
        }

        return $result;
    }

    /**
     * Update the local DOI deposit status and related metadata for the given object.
     */
    public function updateDepositStatus(Journal $context, Issue|Submission|ReviewAssignment $object, int $status, ?string $batchId = null, ?string $failedMsg = null, ?string $successMsg = null)
    {
        if ($object instanceof Submission) {
            $doiIds = Repo::doi()->getPublishedDoisForSubmission($object->getId());
        } else if ($object instanceof Issue) {
            $doiIds = Repo::doi()->getDoisForIssue($object->getId(), true);
        } else {
            $doiIds = Repo::doi()->getDoisForReviewAssignment($object->getId(), true);
        }

        foreach ($doiIds as $doiId) {
            $doi = Repo::doi()->get($doiId);

            $editParams = [
                'status' => $status,
                // Sets new failedMsg or resets to null for removal of previous message
                $this->getFailedMsgSettingName() => $failedMsg,
                $this->getDepositBatchIdSettingName() => $batchId,
                $this->getSuccessMsgSettingName() => $successMsg,
            ];

            if ($status === Doi::STATUS_REGISTERED) {
                $editParams['registrationAgency'] = $this->getName();
            }

            Repo::doi()->edit($doi, $editParams);
        }
    }

    /**
     * Check if the depositXML() result only contains the success-with-warning message
     */
    private function isWarningResult(array $result): bool
    {
        return count($result) === 1 && ($result[0][0] ?? null) === 'plugins.importexport.crossref.register.success.warning';
    }

    /**
     * Get part of the file name based on the object that is being exported
     */
    private function _getObjectFileNamePart(Submission|Issue|ReviewAssignment $object): string
    {
        if ($object instanceof Submission) {
            return 'articles-' . $object->getId();
        }

        if ($object instanceof ReviewAssignment) {
            return 'peerReviews-' . $object->getId();
        }
        return 'issues-' . $object->getId();
    }
}
