# bulkGalleyAssets

A plugin for Open Journal Systems (OJS) that attaches many images and stylesheets to an HTML or XML galley at once.

**Status: planning. There is no plugin code yet.** See [the plan for version 1](docs/plan.md).

## Local test install

You need Docker with Compose, plus `bash` and `curl`.

```sh
docker/setup.sh
```

This starts OJS at <http://localhost:8080/testjournal> with a sample journal, a draft article and a published article. Each article has an HTML and an XML galley without images. Sample images and stylesheets to upload are in `docker/seed/fixtures/assets/`.

Sign in as `admin`, `editor` or `author`. The password is `OJS_TEST_PASSWORD` in `docker/.env`, which the script creates on first run.

To use another OJS 3.5 release or port, delete the install and start again:

```sh
docker compose -f docker/compose.yaml down -v
rm docker/.env
OJS_VERSION=3_5_0-7 OJS_PORT=8081 docker/setup.sh
```

The version must be a tag of the [official OJS image](https://hub.docker.com/r/pkpofficial/ojs/tags). Older OJS lines (3.2 to 3.4) are planned but not supported by this script yet.
