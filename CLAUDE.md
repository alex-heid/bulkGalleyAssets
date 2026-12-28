# bulkGalleyAssets

OJS generic plugin: attach many images and stylesheets at once as dependent files of an HTML or XML galley. The scope of version 1 is in `docs/plan.md`.

## Rules

- Support the owner's OJS installs with one package: **3.5.0-6** and **3.3.0-10, -11, -13, -22 and -25**. Build for 3.5 first. See "OJS 3.3".
- Check hooks, classes and APIs in the OJS source for the tags of those releases (such as `3_3_0-10`). Don't guess. Clone `pkp/ojs` with the submodules `lib/pkp` and `lib/ui-library` outside this repository.
- Work only in this repository. Never modify OJS core.
- One branch and one pull request per change. Never merge; the owner does that.
- Enforce OJS permissions and allowed file types on the server for every upload.
- Test in the Docker install before calling work done. If you can't, say so.
- Explain each pull request in plain language, with steps to try it.
- Never commit passwords, server details or unpublished articles. Test content must be invented.

## Test install

- `docker/setup.sh` starts, installs and seeds OJS 3.5.0-6. OJS 3.3 is not supported by the script yet. It is safe to run again. Users: `admin`, `editor` (section editor), `author`; password in `docker/.env`.
- `docker compose -f docker/compose.yaml down -v` deletes it. Also remove `docker/.env` to change the version.
- `docker compose -f docker/compose.yaml logs ojs` shows PHP errors.
- The repository is mounted read-only as `plugins/generic/bulkGalleyAssets`, so edits are live. The folder name must stay `bulkGalleyAssets`: OJS derives the class `APP\plugins\generic\bulkGalleyAssets\BulkGalleyAssetsPlugin` from it.
- OJS lists a plugin that is only on disk and lets you tick it, but loads it only if it has a row in the `versions` table. `setup.sh` adds the row with `lib/pkp/tools/installPluginVersion.php`.
- `docker run --rm -v "$PWD":/p:ro php:7.3-cli php /p/tests/referenceChecker.php` tests the search for missing files on PHP 7.3, without OJS. `tests/fileChecker.php` tests the file checks in the same way. `tests/zipReader.php` needs the PHP extension `zip`, which that image lacks: use `docker run --rm --entrypoint php -v "$PWD":/p:ro pkpofficial/ojs:3_3_0-10 /p/tests/zipReader.php` (PHP 7.3).
- Submission 1 is a draft, submission 2 is published. The sample galleys reference `missing-figure.png` on purpose. `docker/seed/fixtures/sample-files.zip` has a different `figure-1.png`, two files named `logo.png`, a text file and a `__MACOSX` folder on purpose.

## How OJS 3.5.0-6 handles dependent files

Paths are in `pkp/ojs`. "Tested" means seen in the Docker install; the rest is from reading the source.

**Data**
- A dependent file is a submission file with `fileStage` `SUBMISSION_FILE_DEPENDENT` (17), `assocType` `ASSOC_TYPE_SUBMISSION_FILE` and `assocId` = the submission file ID of the galley file (not the galley ID).
- To list them, the collector needs `includeDependentFiles()`. See `DependentFilesGridDataProvider`.
- `Repo::submissionFile()->supportsDependentFiles($file)` decides which files can have them: `text/html`, `application/xml`, `text/xml`.
- Add with `app()->get('file')->add()` then `Repo::submissionFile()->add()`. Replace with `Repo::submissionFile()->edit($file, ['fileId' => …])`, which keeps the ID, URL and revision history. See `SubmissionFilesUploadForm::execute()`.
- Default genres have the keys `IMAGE` and `STYLE`. A journal can rename or disable them, so look them up by key and check that they are enabled.

**Uploads**
- `POST submissions/{id}/files` refuses dependent files, even for editors (tested: 401). Use a component handler, loaded through the hook `LoadComponentHandler`, because that also exists in 3.3. The API hooks differ: 3.5 has `APIHandler::endpoints::plugin`, 3.3 has `APIHandler::endpoints`.
- Guard it like `FileUploadWizardHandler::authorize()` does for dependent files: `SubmissionFileAccessPolicy` with `SUBMISSION_FILE_ACCESS_MODIFY` on the galley file. The policy reads `stageId` from the request. Component handlers must call `$request->checkCSRF()` themselves.
- `POST temporaryFiles` accepts one file per request and needs the CSRF token (tested).
- **OJS does not check file types here.** The upload wizard accepted a file named `shell.php` as an image (tested). The plugin must check them itself. `classes/FileChecker.php` does, both on upload and before attaching, because other parts of OJS also create temporary files.
- A ZIP goes through the same request as a single file (`uploadFile`), which answers with a list of files. `classes/ZipReader.php` unpacks it; each file then gets the same checks. Limits per ZIP: 500 files and 200 MB unpacked, and PHP's upload limit for each unpacked file.
- `TemporaryFileManager::handleUpload()` only takes uploads, and `createTempFileFromExisting()` doesn't set the name. For files from a ZIP, the handler adds the row with `TemporaryFileDAO` (tested). OJS deletes temporary files after a day.
- Replacing a dependent file needs permission for that file too, as in the upload wizard. An author can't replace a file that an editor uploaded (tested).
- By default, authors can't change even a galley file they uploaded. They need permission to edit the publication (`can_change_metadata` in `stage_assignments`), and lose access once it is published (tested).
- OJS shortens the names of temporary files to 127 characters, so longer names are refused.
- OJS guesses the MIME type of a stored file from its content. The handler sets the type that belongs to the extension.
- OJS lets editors change the files of a published galley through the upload wizard (tested).
- The official Docker image allows 2 MB per file, 8 MB per request and 20 files per request (tested).

**Display**
- `HtmlArticleGalleyPlugin` and `LensGalleyPlugin` replace references with download URLs when the galley is viewed. They match on the end of the reference, so `images/figure-2.png` finds a file named `figure-2.png` (tested).
- They match only double-quoted `src`, `href` and `data` attributes. HTML galleys also support unquoted `url(name)`. Single quotes are not replaced (tested). Neither is `srcset`.
- `e-1.png` also matches a reference to `figure-1.png` and can take its place (tested).
- The reference must end with the URL-encoded file name, in the same case. `figure 1.png`, `año.png` and `a.css?v=2` are not replaced; `figure%201.png` is (tested, except `?v=2`). `url(name)` must match in full, so `url(images/name)` is not replaced (tested).
- `classes/ReferenceChecker.php` follows these rules. Change both together.
- References inside an attached `.css` file are not replaced, so its images and `@import`s don't load (tested).

**Editor screen**
- The galley list is a Vue component with the Pinia store `galleyManager`. Add a menu item with `pkp.registry.storeExtend('galleyManager', …)` and `store.extender.extendFn('getItemActions', …)` (tested).
- A menu item's `name` is the store function OJS calls when it is chosen, so add that function to the store (tested). See `js/galleyMenu.js`.
- Texts used in JavaScript must be listed in `registry/uiLocaleKeysBackend.json` (tested). There is no build step.
- `openDialog({bodyComponent, bodyProps})` accepts a plain object with a `template` string, because OJS ships Vue's template compiler (tested).
- OJS shows one dialog at a time: the error dialog of `useFetch` would replace the plugin's window. Requests from inside the window use `fetch` (from reading the source).
- `useLegacyGridUrl` from `pkp.modules` builds the address of a component handler, also a plugin's (tested). A refused request returns status 200 with `status: false`.
- Authors get no galley menu in 3.5 (tested).
- Shared code is in `pkp.modules` (`useModal`, `useFetch`, `useLocalize`, …). Guide: `lib/ui-library/src/docs/guide/Plugins/Plugins.mdx`.

## OJS 3.3

From the source of all five 3.3.0 releases listed under Rules, unless marked as tested.

- No namespaces; classes load with `import()`. OJS builds for PHP 7.3, so code shared with 3.5 must run on PHP 7.3 and must not use OJS classes. Keep what differs in a small adapter for each line.
- Submission files: `Services::get('submissionFile')` with `getMany()`, `add($file, $request)` and `edit($file, $params, $request)`.
- The galley list is an old grid, and `ArticleGalleyGridHandler::initFeatures()` never calls its hook. To add a row action, use `TemplateManager::fetch`: the template variable `row` is assigned before the hook runs. Not tested yet.
- `POST temporaryFiles`, `LoadComponentHandler` and the upload wizard's permission check for dependent files exist in all five.
- One package can load in both lines (tested with an empty plugin on 3.3.0-10, 3.3.0-25 and 3.5.0-7). 3.3 loads `index.php`; 3.5 loads the namespaced `BulkGalleyAssetsPlugin.php` first.
- The official images for 3.3.0-10, 3.3.0-25 and 3.5.0-6 have the PHP extension `zip` (tested).
- Official images exist for all five. The web installer completed on 3.3.0-10 and 3.3.0-25 (tested). It needs the locale `en_US`, not `en`.

Differences between the 3.3.0 releases:

| | -10 | -11, -13, -22 | -25 |
| --- | --- | --- | --- |
| A new version of an article gets its own copy of the galley files | **no, versions share them** | **no, versions share them** | yes |
| `url(name)` in HTML galleys is replaced | no | yes | yes |
| Authors can no longer change their own galley files once published | no | no | yes |

3.5.0-6 behaves like 3.3.0-25 in all three rows.
