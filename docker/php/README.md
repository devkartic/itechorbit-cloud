# PHP runtime

The parent `Dockerfile` builds the non-root PHP-FPM image used unchanged by web, queue and scheduler. `images.env` pins base images; Composer/npm lockfiles pin application dependencies. Configuration uses private mounted secret files and container-local config cache. No migrations or secret generation occur on startup.

`healthcheck.sh` probes FPM using the bundled FastCGI client. Worker and scheduler use separate Compose entrypoints and Laravel dependency/heartbeat commands. See `docs/application.md` from the workspace root. Docker integration/runtime verification remains a release gate.
