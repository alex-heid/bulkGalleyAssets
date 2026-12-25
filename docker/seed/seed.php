<?php

/**
 * Adds invented test content to the local Docker install: one journal, two test
 * users, and one unpublished and one published article, each with an HTML and an
 * XML galley. No dependent files are attached; that is what the plugin is for.
 *
 * Run by docker/setup.sh. Does nothing if the journal already exists.
 */

use APP\core\Application;
use APP\facades\Repo;
use Illuminate\Support\Facades\DB;
use PKP\cliTool\CommandLineTool;
use PKP\core\Core;
use PKP\db\DAORegistry;
use PKP\security\Role;
use PKP\security\Validation;
use PKP\submissionFile\SubmissionFile;
use PKP\userGroup\UserGroup;

require '/var/www/html/tools/bootstrap.php';

class SeedTool extends CommandLineTool
{
    private const JOURNAL_PATH = 'testjournal';

    private $context;

    public function execute(): void
    {
        if (Application::getContextDAO()->getByPath(self::JOURNAL_PATH)) {
            echo "The sample journal already exists.\n";
            return;
        }

        $request = Application::get()->getRequest();
        $contextService = app()->get('context');

        $context = Application::getContextDAO()->newDataObject();
        $context->setAllData([
            'urlPath' => self::JOURNAL_PATH,
            'name' => ['en' => 'Test Journal'],
            'acronym' => ['en' => 'TJ'],
            'contactName' => 'Test Contact',
            'contactEmail' => 'contact@example.org',
            'primaryLocale' => 'en',
            'supportedLocales' => ['en'],
            'enabled' => true,
        ]);
        $this->context = $contextService->add($context, $request);
        $request->getRouter()->_context = $this->context;

        $editorId = $this->addUser('editor', Role::ROLE_ID_SUB_EDITOR);
        $authorId = $this->addUser('author', Role::ROLE_ID_AUTHOR);

        $issueId = Repo::issue()->add(Repo::issue()->newDataObject([
            'journalId' => $this->context->getId(),
            'volume' => 1,
            'number' => '1',
            'year' => (int) date('Y'),
            'showVolume' => true,
            'showNumber' => true,
            'showYear' => true,
            'published' => true,
            'datePublished' => Core::getCurrentDate(),
        ]));

        $this->addArticle('Draft sample article', $editorId, $authorId, null);
        $this->addArticle('Published sample article', $editorId, $authorId, $issueId);

        echo "Added the sample journal, users and articles.\n";
    }

    private function userGroupId(int $roleId): int
    {
        return UserGroup::withContextIds([$this->context->getId()])
            ->withRoleIds([$roleId])
            ->isDefault(true)
            ->firstOrFail()
            ->id;
    }

    private function addUser(string $username, int $roleId): int
    {
        $user = Repo::user()->newDataObject([
            'userName' => $username,
            'password' => Validation::encryptCredentials($username, getenv('OJS_TEST_PASSWORD')),
            'email' => "{$username}@example.org",
            'givenName' => ['en' => ucfirst($username)],
            'familyName' => ['en' => 'Test'],
            'dateRegistered' => Core::getCurrentDate(),
            'inlineHelp' => 0,
        ]);
        $userId = Repo::user()->add($user);
        Repo::userGroup()->assignUserToGroup($userId, $this->userGroupId($roleId));
        return $userId;
    }

    private function addArticle(string $title, int $editorId, int $authorId, ?int $publishInIssueId): void
    {
        $sectionId = Repo::section()->getCollector()
            ->filterByContextIds([$this->context->getId()])
            ->getMany()
            ->first()
            ->getId();

        $submission = Repo::submission()->newDataObject([
            'contextId' => $this->context->getId(),
            'locale' => 'en',
            'stageId' => WORKFLOW_STAGE_ID_PRODUCTION,
            'submissionProgress' => '',
        ]);
        $publication = Repo::publication()->newDataObject([
            'title' => ['en' => $title],
            'abstract' => ['en' => '<p>Invented text for testing.</p>'],
            'sectionId' => $sectionId,
            'issueId' => $publishInIssueId,
        ]);
        $submissionId = Repo::submission()->add($submission, $publication, $this->context);
        $publicationId = Repo::submission()->get($submissionId)->getData('currentPublicationId');

        Repo::stageAssignment()->build($submissionId, $this->userGroupId(Role::ROLE_ID_SUB_EDITOR), $editorId);
        Repo::stageAssignment()->build($submissionId, $this->userGroupId(Role::ROLE_ID_AUTHOR), $authorId);

        $this->addGalley($submissionId, $publicationId, 'HTML', 'sample-article.html', $editorId);
        $this->addGalley($submissionId, $publicationId, 'XML', 'sample-article.xml', $editorId);

        if ($publishInIssueId) {
            Repo::publication()->publish(Repo::publication()->get($publicationId));
        }
    }

    private function addGalley(int $submissionId, int $publicationId, string $label, string $fileName, int $uploaderId): void
    {
        $galleyId = Repo::galley()->add(Repo::galley()->newDataObject([
            'publicationId' => $publicationId,
            'label' => $label,
            'locale' => 'en',
            'seq' => 0,
        ]));

        $directory = Repo::submissionFile()->getSubmissionDir($this->context->getId(), $submissionId);
        // The fixtures are mounted read-only, and OJS opens the source for writing.
        $temporaryPath = tempnam(sys_get_temp_dir(), 'seed');
        copy(__DIR__ . "/fixtures/{$fileName}", $temporaryPath);
        $fileId = app()->get('file')->add(
            $temporaryPath,
            $directory . '/' . uniqid() . '.' . pathinfo($fileName, PATHINFO_EXTENSION)
        );
        unlink($temporaryPath);

        /** @var \PKP\submission\GenreDAO $genreDao */
        $genreDao = DAORegistry::getDAO('GenreDAO');
        $submissionFileId = Repo::submissionFile()->add(Repo::submissionFile()->newDataObject([
            'submissionId' => $submissionId,
            'fileId' => $fileId,
            'fileStage' => SubmissionFile::SUBMISSION_FILE_PROOF,
            'genreId' => $genreDao->getByKey('SUBMISSION', $this->context->getId())->getId(),
            'name' => ['en' => $fileName],
            'uploaderUserId' => $uploaderId,
            'assocType' => Application::ASSOC_TYPE_REPRESENTATION,
            'assocId' => $galleyId,
        ]));
        Repo::galley()->edit(Repo::galley()->get($galleyId), ['submissionFileId' => $submissionFileId]);
    }
}

// All or nothing, so that a failed run can simply be repeated.
$tool = new SeedTool($argv);
DB::transaction(fn () => $tool->execute());
