<?php

/**
 * The same test content as seed.php, for OJS 3.3: one journal, two test users, and one
 * unpublished and one published article, each with an HTML and an XML galley.
 *
 * Run by docker/setup.sh. Does nothing if the journal already exists.
 */

use Illuminate\Database\Capsule\Manager as Capsule;

require '/var/www/html/tools/bootstrap.inc.php';

import('classes.publication.Publication');
import('lib.pkp.classes.security.Validation');
import('lib.pkp.classes.submission.SubmissionFile');

class SeedTool extends CommandLineTool
{
    private const JOURNAL_PATH = 'testjournal';
    private const LOCALE = 'en_US';

    private $context;

    private $request;

    public function execute(): void
    {
        $contextDao = Application::getContextDAO();
        if ($contextDao->getByPath(self::JOURNAL_PATH)) {
            echo "The sample journal already exists.\n";
            return;
        }

        $this->request = Application::get()->getRequest();
        $this->request->setDispatcher(Application::get()->getDispatcher());
        // OJS records who does these things.
        $admin = DAORegistry::getDAO('UserDAO')->getByUsername('admin');
        Registry::set('user', $admin);
        AppLocale::requireComponents(
            LOCALE_COMPONENT_APP_COMMON,
            LOCALE_COMPONENT_PKP_COMMON,
            LOCALE_COMPONENT_APP_DEFAULT,
            LOCALE_COMPONENT_PKP_DEFAULT,
            LOCALE_COMPONENT_APP_MANAGER,
            LOCALE_COMPONENT_PKP_MANAGER
        );

        $context = $contextDao->newDataObject();
        $context->setAllData([
            'urlPath' => self::JOURNAL_PATH,
            'name' => [self::LOCALE => 'Test Journal'],
            'acronym' => [self::LOCALE => 'TJ'],
            'contactName' => 'Test Contact',
            'contactEmail' => 'contact@example.org',
            'primaryLocale' => self::LOCALE,
            'supportedLocales' => [self::LOCALE],
            'enabled' => true,
        ]);
        $this->context = Services::get('context')->add($context, $this->request);
        $this->request->getRouter()->_contexts[1] = $this->context;

        $editorId = $this->addUser('editor', ROLE_ID_SUB_EDITOR);
        $authorId = $this->addUser('author', ROLE_ID_AUTHOR);

        $issueDao = DAORegistry::getDAO('IssueDAO');
        $issue = $issueDao->newDataObject();
        $issue->setJournalId($this->context->getId());
        $issue->setVolume(1);
        $issue->setNumber('1');
        $issue->setYear((int) date('Y'));
        $issue->setShowVolume(1);
        $issue->setShowNumber(1);
        $issue->setShowYear(1);
        $issue->setShowTitle(0);
        $issue->setPublished(1);
        $issue->setCurrent(1);
        $issue->setDatePublished(Core::getCurrentDate());
        $issue->setAccessStatus(ISSUE_ACCESS_OPEN);
        $issueId = $issueDao->insertObject($issue);

        $this->addArticle('Draft sample article', $editorId, $authorId, null);
        $this->addArticle('Published sample article', $editorId, $authorId, $issueId);

        echo "Added the sample journal, users and articles.\n";
    }

    private function userGroupId(int $roleId): int
    {
        return DAORegistry::getDAO('UserGroupDAO')->getDefaultByRoleId($this->context->getId(), $roleId)->getId();
    }

    private function addUser(string $username, int $roleId): int
    {
        $userDao = DAORegistry::getDAO('UserDAO');
        $user = $userDao->newDataObject();
        $user->setUsername($username);
        $user->setPassword(Validation::encryptCredentials($username, getenv('OJS_TEST_PASSWORD')));
        $user->setEmail("{$username}@example.org");
        $user->setGivenName(ucfirst($username), self::LOCALE);
        $user->setFamilyName('Test', self::LOCALE);
        $user->setDateRegistered(Core::getCurrentDate());
        $user->setInlineHelp(0);
        $userId = $userDao->insertObject($user);
        DAORegistry::getDAO('UserGroupDAO')->assignUserToGroup($userId, $this->userGroupId($roleId));
        return $userId;
    }

    private function addArticle(string $title, int $editorId, int $authorId, ?int $publishInIssueId): void
    {
        $sectionId = DAORegistry::getDAO('SectionDAO')->getByContextId($this->context->getId())->next()->getId();

        $submission = DAORegistry::getDAO('SubmissionDAO')->newDataObject();
        $submission->setAllData([
            'contextId' => $this->context->getId(),
            'locale' => self::LOCALE,
            'stageId' => WORKFLOW_STAGE_ID_PRODUCTION,
            'status' => STATUS_QUEUED,
            'submissionProgress' => 0,
        ]);
        $submission = Services::get('submission')->add($submission, $this->request);
        $submissionId = $submission->getId();

        $publication = DAORegistry::getDAO('PublicationDAO')->newDataObject();
        $publication->setAllData([
            'submissionId' => $submissionId,
            'version' => 1,
            'status' => STATUS_QUEUED,
            'title' => [self::LOCALE => $title],
            'abstract' => [self::LOCALE => '<p>Invented text for testing.</p>'],
            'sectionId' => $sectionId,
            'issueId' => $publishInIssueId,
        ]);
        $publicationId = Services::get('publication')->add($publication, $this->request)->getId();
        Services::get('submission')->edit($submission, ['currentPublicationId' => $publicationId], $this->request);

        $stageAssignmentDao = DAORegistry::getDAO('StageAssignmentDAO');
        $stageAssignmentDao->build($submissionId, $this->userGroupId(ROLE_ID_SUB_EDITOR), $editorId);
        $stageAssignmentDao->build($submissionId, $this->userGroupId(ROLE_ID_AUTHOR), $authorId);

        $this->addGalley($submissionId, $publicationId, 'HTML', 'sample-article.html', $editorId);
        $this->addGalley($submissionId, $publicationId, 'XML', 'sample-article.xml', $editorId);

        if ($publishInIssueId) {
            Services::get('publication')->publish(Services::get('publication')->get($publicationId));
        }
    }

    private function addGalley(int $submissionId, int $publicationId, string $label, string $fileName, int $uploaderId): void
    {
        $galley = DAORegistry::getDAO('ArticleGalleyDAO')->newDataObject();
        $galley->setAllData([
            'publicationId' => $publicationId,
            'label' => $label,
            'locale' => self::LOCALE,
            'seq' => 0,
        ]);
        $galley = Services::get('galley')->add($galley, $this->request);

        $directory = Services::get('submissionFile')->getSubmissionDir($this->context->getId(), $submissionId);
        // The fixtures are mounted read-only, and OJS opens the source for writing.
        $temporaryPath = tempnam(sys_get_temp_dir(), 'seed');
        copy(__DIR__ . "/fixtures/{$fileName}", $temporaryPath);
        $fileId = Services::get('file')->add(
            $temporaryPath,
            $directory . '/' . uniqid() . '.' . pathinfo($fileName, PATHINFO_EXTENSION)
        );
        unlink($temporaryPath);

        $submissionFile = DAORegistry::getDAO('SubmissionFileDAO')->newDataObject();
        $submissionFile->setAllData([
            'submissionId' => $submissionId,
            'fileId' => $fileId,
            'fileStage' => SUBMISSION_FILE_PROOF,
            'genreId' => DAORegistry::getDAO('GenreDAO')->getByKey('SUBMISSION', $this->context->getId())->getId(),
            'name' => [self::LOCALE => $fileName],
            'uploaderUserId' => $uploaderId,
            'assocType' => ASSOC_TYPE_REPRESENTATION,
            'assocId' => $galley->getId(),
        ]);
        $submissionFile = Services::get('submissionFile')->add($submissionFile, $this->request);
        Services::get('galley')->edit($galley, ['submissionFileId' => $submissionFile->getId()], $this->request);
    }
}

// All or nothing, so that a failed run can simply be repeated.
$tool = new SeedTool($argv);
Capsule::connection()->transaction(function () use ($tool) {
    $tool->execute();
});
