FROM php:8.3-cli-bookworm
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev \
    && docker-php-ext-install pdo_pgsql \
    && rm -rf /var/lib/apt/lists/*
WORKDIR /app
COPY src/ src/
COPY examples/ examples/
COPY tests/ tests/
COPY demo.php .
CMD ["sh", "-ec", "php demo.php && php tests/run.php"]
