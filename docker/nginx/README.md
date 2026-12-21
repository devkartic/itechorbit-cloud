# Application HTTP server

The parent Dockerfile's `web` target contains only the public assets from the same PHP release. Nginx runs as uid 101, on internal port 8080. Only `/index.php` reaches FastCGI; other PHP and dotfile paths are rejected. Safe access logging omits query strings and credentials. `/up` traverses the PHP application; `/healthz` is only Nginx process readiness.

There is no host port mapping. The separate gateway routes configured dashboard/API hostnames over the isolated application edge network.
