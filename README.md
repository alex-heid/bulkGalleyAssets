# bulkGalleyAssets

A plugin for Open Journal Systems (OJS) that attaches many images and stylesheets to an HTML or XML galley at once.

The plugin adds a menu item, **Add images and styles**, to HTML and XML galleys. There you can add several images and stylesheets at once, or a ZIP that contains them, choose what happens to files that already exist, and see which files the galley refers to are still missing.

One package works on OJS 3.5 and 3.3. It was installed and tried on 3.5.0-6 and 3.3.0-10, -11, -13, -22 and -25. OJS 3.4 is not supported.

## Install

You need the package, `bulkGalleyAssets-<version>.tar.gz` (see [Build the package](#build-the-package)), and an account that is **site administrator** in OJS. Journal managers can turn the plugin on and off, but not install it.

1. Back up the OJS database and files, as before any change to a live journal.
2. In OJS, open Settings > Website > Plugins and click **Upload A New Plugin**.
3. Choose the `.tar.gz` file. Don't unpack or rename it. Click **Save**. OJS answers "Successfully installed version …".
4. Under **Generic Plugins**, tick **Bulk Galley Assets**. If OJS hosts several journals, do this step in each journal that should use it.

To **update**, click the small arrow next to **Bulk Galley Assets**, then **Upgrade**, and choose the new package. The plugin stays on. To **remove** the plugin, use **Delete** in the same place. Images and stylesheets that are already attached stay attached.

### If the upload doesn't work

- **OJS can't write the files:** the web server must be allowed to write to the folder `plugins/generic`.
- **OJS 3.3 can't unpack the file:** the setting `tar` under `[cli]` in `config.inc.php` must point to the `tar` program, usually `/bin/tar`.
- **Uploading plugins isn't possible on your server:** unpack the package in `plugins/generic`, so that the folder is `plugins/generic/bulkGalleyAssets`. Then run this in the OJS folder, as the web server's user:

  ```sh
  php lib/pkp/tools/installPluginVersion.php plugins/generic/bulkGalleyAssets/version.xml
  ```

## Use

1. Open an article, then Publication > Galleys.
2. Open the menu of an HTML or XML galley: the three dots in OJS 3.5, the small arrow next to the galley in OJS 3.3. Choose **Add images and styles**.
3. Drop the files or a ZIP, check the list, and click **Attach files**.

Good to know:

- **OJS 3.3** doesn't allow changes to the galleys of a published version, so there the menu item only appears for unpublished versions.
- **In 3.3.0-10, -11, -13 and -22**, a new version of an article shares its galley files with the earlier versions, so readers see changes immediately. The plugin warns about this.
- **File size:** the window shows the limit per file, also for a ZIP. It comes from `upload_max_filesize` and `post_max_size` in the server's PHP settings.

[The plan for version 1](docs/plan.md) lists what the plugin does and doesn't do.

## Build the package

```sh
tools/package.sh
```

This writes `dist/bulkGalleyAssets-<version>.tar.gz` from the last commit. The version is in `version.xml`. Raise it, and the date, for every new package: OJS only upgrades to a higher version.

## Local test install

You need Docker with Compose, plus `bash` and `curl`.

**On Windows**, set this up once:

1. In PowerShell as administrator, run `wsl --install -d Ubuntu`, restart the PC, and open **Ubuntu** from the Start menu to finish the setup.
2. Install [Docker Desktop](https://www.docker.com/products/docker-desktop/). In its settings, under Resources > WSL integration, switch on **Ubuntu**.
3. Type all commands below in the Ubuntu window, not in PowerShell.

Get the code and start the install:

```sh
git clone https://github.com/alex-heid/bulkGalleyAssets.git
cd bulkGalleyAssets
docker/setup.sh
```

This starts OJS at <http://localhost:8080/testjournal> with a sample journal, a draft article and a published article. Each article has an HTML and an XML galley without images. Sample images and stylesheets to upload are in `docker/seed/fixtures/assets/`. A sample ZIP is in `docker/seed/fixtures/sample-files.zip`, with two deliberate problems: two files named `logo.png` and a text file.

Sign in as `admin`, `editor` or `author`. The password is `OJS_TEST_PASSWORD` in `docker/.env`, which the script creates on first run. To see it, run `grep OJS_TEST_PASSWORD docker/.env`.

To turn the plugin on, sign in as `admin`, open Settings > Website > Plugins, and tick **Bulk Galley Assets** under Generic Plugins. If it is listed but does nothing, run `docker/setup.sh` again: it registers the plugin in an install that is older than the plugin.

### OJS 3.3

Start any OJS 3.3.0 release next to the 3.5 install, each with its own journal and password:

```sh
OJS_VERSION=3_3_0-10 docker/setup.sh
OJS_VERSION=3_3_0-25 docker/setup.sh
```

They run at <http://localhost:8310/testjournal> and <http://localhost:8325/testjournal>: the port is 8300 plus the last number of the release. The passwords are in `docker/.env.3_3_0-10` and `docker/.env.3_3_0-25`. The script prints the commands to stop or delete each one.

### Try the package

The installs above use the plugin directly from this folder, so the package can't be installed there. `WITHOUT_PLUGIN=1` starts another install that doesn't have the plugin:

```sh
WITHOUT_PLUGIN=1 docker/setup.sh
OJS_VERSION=3_3_0-10 WITHOUT_PLUGIN=1 docker/setup.sh
```

They run at <http://localhost:8180/testjournal> and <http://localhost:8410/testjournal>: the port is 100 higher than usual. The passwords are in `docker/.env.package` and `docker/.env.3_3_0-10.package`. Build the package, then follow [Install](#install) as `admin`.

### Other releases and ports

To use another OJS 3.5 release or port, delete the install and start again:

```sh
docker compose -f docker/compose.yaml down -v
rm docker/.env
OJS_VERSION=3_5_0-6 OJS_PORT=8081 docker/setup.sh
```

The version must be a tag of the [official OJS image](https://hub.docker.com/r/pkpofficial/ojs/tags).
