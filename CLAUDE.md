# bulkGalleyAssets

OJS generic plugin: attach many images and stylesheets at once as dependent files of an HTML or XML galley. The scope of version 1 is in `docs/plan.md`.

## Rules

- Support the owner's OJS installs, which range from **3.2.x to 3.5.0-7**, with one package. Build for 3.5 first. See "Older OJS versions".
- Check hooks, classes and APIs in the OJS source for every supported line. Don't guess. Clone `pkp/ojs` with the submodules `lib/pkp` and `lib/ui-library` outside this repository.
- Work only in this repository. Never modify OJS core.
- One branch and one pull request per change. Never merge; the owner does that.
- Enforce OJS permissions and allowed file types on the server for every upload.
- Test in the Docker install before calling work done. If you can't, say so.
- Explain each pull request in plain language, with steps to try it.
- Never commit passwords, server details or unpublished articles. Test content must be invented.

## Test install

- `docker/setup.sh` starts, installs and seeds OJS 3.5. Older lines are not supported by the script yet. It is safe to run again. Users: `admin`, `editor` (section editor), `author`; password in `docker/.env`.
- `docker compose -f docker/compose.yaml down -v` deletes it. Also remove `docker/.env` to change the version.
- `docker compose -f docker/compose.yaml logs ojs` shows PHP errors.
- The repository is mounted read-only as `plugins/generic/bulkGalleyAssets`, so edits are live. The folder name must stay `bulkGalleyAssets`: OJS derives the class `APP\plugins\generic\bulkGalleyAssets\BulkGalleyAssetsPlugin` from it.
- Submission 1 is a draft, submission 2 is published. The sample galleys reference `missing-figure.png` on purpose.

## How OJS 3.5.0-7 handles dependent files

Paths are in `pkp/ojs`. "Tested" means seen in the Docker install; the rest is from reading the source.

**Data**
- A dependent file is a submission file with `fileStage` `SUBMISSION_FILE_DEPENDENT` (17), `assocType` `ASSOC_TYPE_SUBMISSION_FILE` and `assocId` = the submission file ID of the galley file (not the galley ID).
- To list them, the collector needs `includeDependentFiles()`. See `DependentFilesGridDataProvider`.
- `Repo::submissionFile()->supportsDependentFiles($file)` decides which files can have them: `text/html`, `application/xml`, `text/xml`.
- Add with `app()->get('file')->add()` then `Repo::submissionFile()->add()`. Replace with `Repo::submissionFile()->edit($file, ['fileId' => …])`, which keeps the ID, URL and revision history. See `SubmissionFilesUploadForm::execute()`.
- Default genres have the keys `IMAGE` and `STYLE`. A journal can rename or disable them, so look them up by key and check that they are enabled.

**Uploads**
- `POST submissions/{id}/files` refuses dependent files, even for editors (tested: 401). Use a component handler, loaded through the hook `LoadComponentHandler`, because that also exists in 3.2 to 3.4. The API hooks differ: `APIHandler::endpoints::plugin` is new in 3.5, and `APIHandler::endpoints` no longer works there.
- Guard it like `FileUploadWizardHandler::authorize()` does for dependent files: `SubmissionFileAccessPolicy` with `SUBMISSION_FILE_ACCESS_MODIFY` on the galley file. The policy reads `stageId` from the request. Component handlers must call `$request->checkCSRF()` themselves.
- `POST temporaryFiles` accepts one file per request and needs the CSRF token (tested).
- **OJS does not check file types here.** The upload wizard accepted a file named `shell.php` as an image (tested). The plugin must check them itself.
- OJS lets editors change the files of a published galley through the upload wizard (tested).
- The official Docker image allows 2 MB per file, 8 MB per request and 20 files per request (tested).

**Display**
- `HtmlArticleGalleyPlugin` and `LensGalleyPlugin` replace references with download URLs when the galley is viewed. They match on the end of the reference, so `images/figure-2.png` finds a file named `figure-2.png` (tested).
- They match only double-quoted `src`, `href` and `data` attributes. HTML galleys also support unquoted `url(name)`. Single quotes are not replaced (tested). Neither is `srcset`.
- `e-1.png` also matches a reference to `figure-1.png` and can take its place (tested).
- References inside an attached `.css` file are not replaced, so its images and `@import`s don't load (tested).

**Editor screen**
- The galley list is a Vue component with the Pinia store `galleyManager`. Add a menu item with `pkp.registry.storeExtend('galleyManager', …)` and `store.extender.extendFn('getItemActions', …)` (tested).
- Shared code is in `pkp.modules` (`useModal`, `useFetch`, `useLocalize`, …). Guide: `lib/ui-library/src/docs/guide/Plugins/Plugins.mdx`.

## Older OJS versions

From the source of 3.2.1-5, 3.3.0-25 and 3.4.0-13, unless marked as tested.

| | 3.2 | 3.3 | 3.4 | 3.5 |
| --- | --- | --- | --- | --- |
| Oldest PHP OJS builds for | 7.2 | 7.3 | 8.0 | 8.2 |
| Classes | `import()`, no namespaces | `import()`, no namespaces | namespaces | namespaces |
| Submission files | `SubmissionFileManager`, `SubmissionFileDAO`; a file ID plus a revision | `Services::get('submissionFile')` | `Repo::submissionFile()` | `Repo::submissionFile()` |
| Galley list | old grid | old grid | old grid | Vue, Pinia store `galleyManager` |
| A new version of an article copies its galley files | **no, versions share them** | yes | yes | yes |
| `url(name)` in HTML galleys is replaced | no | yes | yes | yes |

- One package can load in all four (tested with an empty plugin on 3.2.1-0, 3.3.0-25, 3.4.0-13 and 3.5.0-7). 3.2 and 3.3 load `index.php`; 3.4 and 3.5 load the namespaced `BulkGalleyAssetsPlugin.php` first.
- Shared PHP must run on PHP 7.2 and must not use OJS classes. Keep everything that differs between lines in a small adapter for each line.
- In the old grid, `ArticleGalleyGridHandler::initFeatures()` never calls its hook. To add a row action, use `TemplateManager::fetch`: the template variable `row` is assigned before the hook runs. Not tested yet.
- `POST temporaryFiles` and the upload wizard's permission check for dependent files exist in all four.
- Official images exist for 3.2.1-0 to 3.2.1-4, 3.3 and 3.4. The web installer completed on 3.2.1-0, 3.3.0-25 and 3.4.0-13 (tested). 3.2 and 3.3 need the locale `en_US`, not `en`.
