# The stand's gateway for non-mail channels (HIL-492, HIL-653).
#
# The stand runs its own provider endpoints over HTTPS. Message channels forward
# caught SMS and Telegram messages to Mailpit, where the runner reads them in
# the same inbox as mail. Other channels serve HTTP responses directly, including
# OAuth pages, model answers, flag images and, in test mode, CLDR package manifests
# and archives. Test routes let specs arrange provider behavior and clean up state.
#
# It speaks real TLS, and speaks it through the framework's own server (HIL-921): the
# daemon verifies this gateway exactly as it verifies a provider in production, and an
# emulator on plain HTTP would hide the read that only an encrypted stream produces
# (HIL-732). There is no built-in server any more - it cannot do TLS at all. The
# framework is not copied in: the stack mounts it read-only at /hilos/framework, and
# bin/serve.php loads the classes it needs from there, so there are still no composer
# dependencies to keep current. What the image adds is what that server needs to run:
# the extensions below, in the daemon's own order.
#
# The version tracks the framework's own, not the reference mock's: the gateway runs
# the framework's classes, written in the same PHP as the rest of the repository, and
# an older image would not parse them - the container would not come up at all.
FROM php:8.5.13-cli@sha256:e33c9c494e41d56e18c4e9609b98dbdeac68682916cd7d2917582492a6e15618

# libevent-dev and libssl-dev: what the PECL "event" extension is compiled against.
RUN apt-get update && apt-get install -y --no-install-recommends \
    libevent-dev \
    libssl-dev \
 && rm -rf /var/lib/apt/lists/*

# sockets BEFORE event (critical, as in the daemon's image); pcntl lets the process stop
# on SIGTERM instead of waiting out the container's stop timeout.
RUN docker-php-ext-install -j$(nproc) sockets pcntl posix

RUN rm -f /usr/local/etc/php/conf.d/docker-php-ext-sockets.ini \
 && echo "extension=sockets" > /usr/local/etc/php/conf.d/20-sockets.ini

COPY --from=hilos-event . /tmp/hilos-event/
RUN sh /tmp/hilos-event/install.sh \
 && rm -rf /tmp/hilos-event

WORKDIR /app

COPY bin /app/bin
COPY src /app/src
COPY tls/server.pem tls/ca.pem /app/tls/

CMD ["php", "/app/bin/serve.php"]
