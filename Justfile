set dotenv-load := false

# Set MAGO_BIN=/path/to/mago to run checks against a different binary.
mago := env_var_or_default("MAGO_BIN", "vendor/bin/mago")

# The Zensical version that builds the docs site.
zensical := "0.1.1"

validate:
    composer validate --strict --no-check-publish

syntax:
    find src bin resources tests -name '*.php' -print0 | xargs -0 -n1 php -l
    php -l bin/mago-mockery-worker

spec:
    php tests/check-spec.php

test:
    MAGO_BIN={{mago}} php tests/run.php
    vendor/bin/phpunit tests/runtime

# Installs the pinned Zensical version into .venv when missing or outdated.
docs-env:
    test "$(.venv/bin/zensical --version 2>/dev/null)" = "{{zensical}}" || (python3 -m venv .venv && .venv/bin/pip install --quiet "zensical=={{zensical}}")

# Builds the docs site into site/ and fails on broken links or anchors.
docs-build: docs-env
    .venv/bin/zensical build --strict

# Serves the docs site with live reload on http://127.0.0.1:8000.
docs: docs-env
    .venv/bin/zensical serve

check-ci: validate syntax spec test docs-build
