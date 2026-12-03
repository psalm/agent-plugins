# The MCP server of the Psalm of a project, or of the psalm.phar beside the launcher when the project has none. Run it
# with the project mounted at its own path, so that the paths the agent passes exist in the container:
# docker run -i --rm --mount type=bind,src=$PWD,dst=$PWD --workdir $PWD ghcr.io/psalm/psalm-mcp
FROM php:8.5-cli-alpine

RUN apk add --no-cache --virtual .build-deps $PHPIZE_DEPS linux-headers \
    && docker-php-ext-install pcntl \
    && apk del .build-deps

COPY scripts/server.php /opt/psalm/scripts/server.php
COPY psalm.phar /opt/psalm/psalm.phar

LABEL io.modelcontextprotocol.server.name="io.github.psalm/psalm"
LABEL org.opencontainers.image.source="https://github.com/psalm/agent-plugins"
LABEL org.opencontainers.image.description="Psalm static analysis for PHP as an MCP server"
LABEL org.opencontainers.image.licenses="MIT"

ENTRYPOINT ["php", "/opt/psalm/scripts/server.php", "mcp"]
