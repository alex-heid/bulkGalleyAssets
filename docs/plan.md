# Plan for version 1

One plugin package for the OJS versions you run: 3.5.0-6 and 3.3.0-10, -11, -13, -22 and -25.

## What you will see

1. In the galley list of an article, the menu of an HTML or XML galley gets a new item, **Add images and styles**.
2. You drop in several files, or a ZIP.
3. Before anything is attached, you see a list of:
   - new files
   - files whose name already exists, each with **Replace** or **Skip** (Skip is preselected)
   - files that can't be used, with the reason
4. You confirm, and the plugin attaches the files.
5. You see which files the galley references that are still missing. You can also open this list without uploading anything.

## Rules

- **Who:** anyone OJS already allows to change that galley's files. The server checks this on every request. Published articles can be changed if OJS allows it, after a warning. OJS 3.5 allows it. OJS 3.3 doesn't: unpublish the article or create a new version first.
- **File types:** PNG, JPEG, GIF, WebP, SVG and CSS. The content must match the file extension. SVG files containing scripts are refused.
- **ZIP files:** folders are flattened, because OJS matches on file name. Two files with the same name in different folders are reported, not guessed. The plugin limits the number of files and the unpacked size, and ignores system files such as `__MACOSX`.
- **Replacing:** keeps the file's place in OJS and its earlier revision. In OJS 3.3.0-10, -11, -13 and -22, all versions of an article share their galley files, so a change also shows in older published versions. The plugin warns about this.
- **Large uploads:** files are sent one at a time, so the server's limit of files per request doesn't apply. The size limit per file, including a ZIP, still does and is shown.

## Limits in OJS that affect the result

I tested these on 3.5.0-6. OJS 3.3 uses nearly the same code. On 3.3.0-10, images in a `<style>` block of an HTML galley don't load either. Attaching a file is not always enough for it to show:

- Images used inside an attached `.css` file don't load.
- References in single quotes are not connected to the attached file.
- A file named `e-1.png` can appear in place of `figure-1.png`.

Version 1 will warn about these cases next to the missing files. Fixing them is out of scope.

## Supporting OJS 3.3 and 3.5

One package works for both, so fixes only have to be made once.

- **The same in both:** the upload window, the file checks, ZIP reading and the search for missing files.
- **Different:** how the menu item is added, and how OJS stores the files. Each gets a small separate part for this.

I checked with an empty plugin that one package loads in 3.3.0-10, 3.3.0-25 and 3.5.0-7. The shared code has to be written for PHP 7.3, which OJS 3.3 is built for.

I recommend upgrading the four older 3.3 installs to 3.3.0-25. There, each new version of an article gets its own copy of the galley files. Versions created before the upgrade still share theirs. The plugin doesn't depend on the upgrade.

## Steps, one pull request each

1. **Plugin skeleton for 3.5:** can be enabled in OJS and shows the menu item.
2. **Missing files:** read the galley, compare with the attached files, and show the list and warnings.
3. **Upload several files:** check types and permissions, show the list, ask before replacing, attach.
4. **ZIP upload:** the same flow with a ZIP.
5. **OJS 3.3:** the menu item, file storage and Docker test install for 3.3, tested on 3.3.0-10 and 3.3.0-25, the oldest and newest you run.
6. **Release package:** a `.tar.gz` that installs through the OJS plugin page, with instructions. It is installed once on each of your six versions in Docker. See [Install](../README.md#install).

Each step is tested in Docker as `editor` and `author`, on HTML and XML galleys, on the draft and the published article.

## Decided

- Published articles can be changed where OJS allows it, with a warning.
- SVG images are allowed, except files containing scripts.

## Not in version 1

Creating galleys, uploading the HTML or XML file itself, editing the galley's text, fonts, scripts, video, and other OJS versions.
