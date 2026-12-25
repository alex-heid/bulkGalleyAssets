# Plan for version 1

For OJS 3.2.x to 3.5.0-7, with one plugin package for all of them.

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

- **Who:** anyone OJS already allows to change that galley's files. The server checks this on every request. Published articles can be changed if OJS allows it, after a warning.
- **File types:** PNG, JPEG, GIF, WebP, SVG and CSS. The content must match the file extension. SVG files containing scripts are refused.
- **ZIP files:** folders are flattened, because OJS matches on file name. Two files with the same name in different folders are reported, not guessed. The plugin limits the number of files and the unpacked size, and ignores system files such as `__MACOSX`.
- **Replacing:** keeps the file's place in OJS and its earlier revision. In OJS 3.2, all versions of an article share their galley files, so a change also shows in older published versions. The plugin warns about this.
- **Large uploads:** files are sent one at a time, so the server's limit of files per request doesn't apply. The size limit per file, including a ZIP, still does and is shown.

## Limits in OJS that affect the result

I tested these on 3.5.0-7. The older versions use nearly the same code. Attaching a file is not always enough for it to show:

- Images used inside an attached `.css` file don't load.
- References in single quotes are not connected to the attached file.
- A file named `e-1.png` can appear in place of `figure-1.png`.

Version 1 will warn about these cases next to the missing files. Fixing them is out of scope.

## Supporting OJS 3.2 to 3.5

OJS changed a lot between these versions, but the parts this plugin needs exist in all of them.

- **The same in every version:** the upload window, the file checks, ZIP reading and the search for missing files.
- **Different per version:** how the menu item is added, and how OJS stores the files. Each version gets a small separate part for this.

I recommend one package over a separate plugin per version, so fixes only have to be made once. The cost is that the shared code has to be written for the old PHP 7.2. I checked with an empty plugin that one package loads in 3.2.1, 3.3, 3.4 and 3.5.

OJS 3.2 takes the most work, because it stores files differently. It also hasn't been supported by PKP, the makers of OJS, since 2023. That is why it comes last: if you upgrade those installs first, the step can be dropped.

## Steps, one pull request each

1. **Plugin skeleton for 3.5:** can be enabled in OJS and shows the menu item.
2. **Missing files:** read the galley, compare with the attached files, and show the list and warnings.
3. **Upload several files:** check types and permissions, show the list, ask before replacing, attach.
4. **ZIP upload:** the same flow with a ZIP.
5. **OJS 3.4**, including the Docker test install.
6. **OJS 3.3**, including the Docker test install.
7. **OJS 3.2**, including the Docker test install.
8. **Release package:** a `.tar.gz` that installs through the OJS plugin page, with instructions.

Each step is tested in Docker as `editor` and `author`, on HTML and XML galleys, on the draft and the published article.

## Decided

- Published articles can be changed where OJS allows it, with a warning.
- SVG images are allowed, except files containing scripts.

## Still open

- The exact version of each install. It decides which older versions are needed and what to test on.

## Not in version 1

Creating galleys, uploading the HTML or XML file itself, editing the galley's text, fonts, scripts, video, and OJS older than 3.2.
