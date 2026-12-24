# bulkGalleyAssets

OJS generic plugin: attach many images and stylesheets at once as dependent files of an HTML or XML galley. The scope of version 1 is in `docs/plan.md`.

## Rules

- Target OJS **3.5.0-7** (tag `3_5_0-7`). This is an assumption until the owner confirms their version.
- Check hooks, classes and APIs in the OJS source for that tag. Don't guess. Clone `pkp/ojs` with the submodules `lib/pkp` and `lib/ui-library` outside this repository.
- Work only in this repository. Never modify OJS core.
- One branch and one pull request per change. Never merge; the owner does that.
- Enforce OJS permissions and allowed file types on the server for every upload.
- Test in the Docker install before calling work done. If you can't, say so.
- Explain each pull request in plain language, with steps to try it.
- Never commit passwords, server details or unpublished articles. Test content must be invented.

## Test install

- `docker/setup.sh` starts, installs and seeds OJS. It is safe to run again. Users: `admin`, `editor` (section editor), `author`; password in `docker/.env`.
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
- `POST submissions/{id}/files` refuses dependent files, even for editors (tested: 401). The plugin needs its own API controller, registered in the hook `APIHandler::endpoints::plugin` with `registerPluginApiControllers()`.
- Guard it like `FileUploadWizardHandler::authorize()` does for dependent files: `SubmissionFileAccessPolicy` with `SUBMISSION_FILE_ACCESS_MODIFY` on the galley file. The policy reads `stageId` from the request.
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
