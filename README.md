# bulkGalleyAssets

A plugin for Open Journal Systems (OJS) that attaches many images and stylesheets to an HTML or XML galley at once.

**Status: in development.** The plugin works on OJS 3.5 and 3.3. It can be enabled and adds a menu item, **Add images and styles**, to HTML and XML galleys. There you can add several images and stylesheets at once, or a ZIP that contains them, choose what happens to files that already exist, and see which files the galley refers to are still missing.

In OJS 3.3 you find it by clicking the small arrow next to the galley. OJS 3.3 doesn't allow changes to the galleys of a published version, so there the menu item only appears for unpublished versions. There is no package to install on a real journal yet. See [the plan for version 1](docs/plan.md).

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

### Other releases and ports

To use another OJS 3.5 release or port, delete the install and start again:

```sh
docker compose -f docker/compose.yaml down -v
rm docker/.env
OJS_VERSION=3_5_0-6 OJS_PORT=8081 docker/setup.sh
```

The version must be a tag of the [official OJS image](https://hub.docker.com/r/pkpofficial/ojs/tags).
