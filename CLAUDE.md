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

- `docker/setup.sh` starts, installs and seeds OJS 3.5.0-6 on port 8080. It is safe to run again. Users: `admin`, `editor` (section editor), `author`; password in `docker/.env`.
- `OJS_VERSION=3_3_0-10 docker/setup.sh` does the same for a 3.3.0 release, next to 3.5: project `bulk-galley-assets-3_3_0-10`, port 8310 (8300 + last number), settings in `docker/.env.3_3_0-10`. Tested with all five.
- `WITHOUT_PLUGIN=1 docker/setup.sh`, also with `OJS_VERSION`, starts an install without the plugin, to try the package: ports 8180 and 8400 + last number, settings in `docker/.env.package` and `docker/.env.3_3_0-10.package`, project names end in `-package`.
- `docker compose -f docker/compose.yaml down -v` deletes 3.5. Also remove `docker/.env` to change the version. For 3.3 use `docker compose -p bulk-galley-assets-3_3_0-10 down -v`.
- In the 3.3 images, run PHP tools as the web server's user (`exec -u apache`). Files made by root can't be changed by OJS.
- 3.3 shows "There was a problem sending an email" at some steps, because the test install has no mail server.
- `docker compose -f docker/compose.yaml logs ojs` shows PHP errors.
- The code: `classes/` is shared by 3.3 and 3.5. `AssetsManager` has the whole flow and reaches OJS through the interface `GalleyStore`, which `ojs33/` and `ojs35/` implement. `js/assetsWindow.js` is the shared window (Vue 2 and 3); `js/galleyMenu.js` opens it in 3.5, `js/openWindow33.js` in 3.3.
- The repository is mounted read-only as `plugins/generic/bulkGalleyAssets`, so edits are live. The folder name must stay `bulkGalleyAssets`: OJS derives the class `APP\plugins\generic\bulkGalleyAssets\BulkGalleyAssetsPlugin` from it.
- OJS lists a plugin that is only on disk and lets you tick it, but loads it only if it has a row in the `versions` table. `setup.sh` adds the row with `lib/pkp/tools/installPluginVersion.php`.
- `docker run --rm -v "$PWD":/p:ro php:7.3-cli php /p/tests/referenceChecker.php` tests the search for missing files on PHP 7.3, without OJS. `tests/fileChecker.php` tests the file checks in the same way. `tests/zipReader.php` needs the PHP extension `zip`, which that image lacks: use `docker run --rm --entrypoint php -v "$PWD":/p:ro pkpofficial/ojs:3_3_0-10 /p/tests/zipReader.php` (PHP 7.3).
- Submission 1 is a draft, submission 2 is published. The sample galleys reference `missing-figure.png` on purpose. `docker/seed/fixtures/sample-files.zip` has a different `figure-1.png`, two files named `logo.png`, a text file and a `__MACOSX` folder on purpose.

## Package

- `tools/package.sh` builds `dist/bulkGalleyAssets-<version>.tar.gz` from the last commit. It lists the files that go in: add new files at the top level there.
- Raise `<release>` in `version.xml` for every new package. OJS refuses to upgrade to the same or a lower version, and refuses a lower one even after the plugin was deleted (tested).
- 3.3 needs the folder in the package to be named like the letters and digits at the start of the file name, and unpacks with the server's `tar`, which can be BusyBox. 3.5 uses PHP's `PharData`. Both accept the `ustar` format (tested on all six).
- Install, Upgrade and Delete through the plugin page work on all six. Attached files stay after Delete (tested).
- After an upgrade or an install, run the upload on a draft and a published article, not only the installer.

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
- The galley list is an old grid, and `ArticleGalleyGridHandler::initFeatures()` never calls its hook. The plugin adds the row action in the hook `TemplateManager::fetch` for `controllers/grid/gridRow.tpl`: the template variable `row` is assigned before the hook runs (tested).
- **3.3 refuses changes to galleys of a published version**, for editors too: `ArticleGalleyGridHandler::canEdit()` and `RepresentationUploadAccessPolicy`. The policy for dependent files alone doesn't check this, so the handler does (tested).
- `LoadComponentHandler` in 3.3 needs only the component name: OJS then loads `ojs33/GalleyAssetsHandler.inc.php` itself (tested).
- 3.3 has Vue 2.6 as `pkp.Vue`, with the template compiler (tested). A `<template v-for>` can't have a `key` there.
- A window asks before closing if a listener for `containerClose` on its first `<form>` sets `closePermitted` to false (tested). Vue instances listed in the `AjaxModal` are destroyed on closing.
- `pkp.localeKeys` is printed before the hook `TemplateManager::display`, so the handler sends the texts with the window.
- 3.3 locale folders are named `en_US` and `es_ES`. The plugin's `getLocaleFilename()` maps them to the 3.5 folders `en` and `es`, and falls back to `en`.
- `POST temporaryFiles`, `LoadComponentHandler` and the upload wizard's permission check for dependent files exist in all five.
- `index.php` must also work in 3.5: its `installPluginVersion.php` includes the file, although the plugin registry doesn't (tested).
- One package can load in both lines (tested with an empty plugin on 3.3.0-10, 3.3.0-25 and 3.5.0-7). 3.3 loads `index.php`; 3.5 loads the namespaced `BulkGalleyAssetsPlugin.php` first.
- The official images for 3.3.0-10, 3.3.0-25 and 3.5.0-6 have the PHP extension `zip` (tested).
- Official images exist for all five. The web installer completed on 3.3.0-10 and 3.3.0-25 (tested). It needs the locale `en_US`, not `en`.

Differences between the 3.3.0 releases. The first two rows are tested on all five:

| | -10 | -11, -13, -22 | -25 |
| --- | --- | --- | --- |
| A new version of an article gets its own copy of the galley files | **no, versions share them** (the plugin warns) | **no, versions share them** (the plugin warns) | yes |
| `url(name)` in HTML galleys is replaced | **no** (the plugin warns) | yes | yes |
| Authors can no longer change their own galley files once published | no | no | yes |

3.5.0-6 behaves like 3.3.0-25 in all three rows.
