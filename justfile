current_dir := justfile_directory()

image := "laravel-stoli"

composer_image := "composer:2.11.3"

# Default is the same as `make` used to be: build the docker image.
default: build

# Build the docker image used to run the test suite.
build: deps
    docker build -t {{image}} .

# Remove the docker image.
clean:
    docker rmi {{image}}

# Run composer install inside the composer container.
composer-install:
    @just composer install

# Run composer update inside the composer container.
composer-update:
    @just composer update

# Run composer require interactively inside the composer container.
composer-require:
    @just composer require '-ti --interactive'

# Run composer inside its container, mounted at /app as the host user. The second
# argument is extra docker run flags, e.g. `just composer update ''`.
composer composer_args='install' docker_flags='':
    docker run --rm {{docker_flags}} --volume {{current_dir}}:/app --user $(id -u):$(id -g) \
        {{composer_image}} {{composer_args}} \
            --ignore-platform-reqs \
            --no-ansi

# Refresh composer dependencies before running the tests.
deps: composer-install

# Run phpunit inside the built image and check the runtime modules with node.
# Depends on build: the image holds the sources, so it has to exist and be current.
# The TypeScript check needs its own node dependencies, installed first; it runs as the
# host user so they are not left owned by root.
# Test filtering goes through the environment: FILTER_TEST_OPTIONS=--filter=x just test
test: build test-js
    docker run --rm -v {{current_dir}}:/app -w /app --user $(id -u):$(id -g) -e HOME=/tmp -e STOLI_REQUIRE_TSC=1 {{image}} \
        sh -c 'npm ci --prefix tests/typescript --no-audit --no-fund --silent && vendor/bin/phpunit ${FILTER_TEST_OPTIONS:-} --testdox'

# Run larastan at max level over config, src and tests inside the built image.
analyse: build
    docker run --rm -v {{current_dir}}:/app -w /app {{image}} vendor/bin/phpstan analyse --memory-limit=1G

# The runtime modules are checked with node: transpiled from resources/ by the TypeScript
# compiler the type check installs.
test-js:
    npm ci --prefix {{current_dir}}/tests/typescript --no-audit --no-fund --silent
    node {{current_dir}}/tests/runtime.test.mjs

# Run every end-to-end scenario in a real Laravel application, see e2e/run.sh.
# Pick the versions, e.g. `just e2e 8.2 12 22 5.8`; `only` runs one scenario by index.
e2e php='8.4' laravel='12' node='22' typescript='latest' only='':
    docker build -f e2e/Dockerfile -t stoli-e2e:{{php}}-{{laravel}}-{{node}}-{{typescript}} \
        --build-arg PHP_VERSION={{php}} --build-arg LARAVEL_VERSION={{laravel}} \
        --build-arg NODE_VERSION={{node}} --build-arg TYPESCRIPT_VERSION={{typescript}} {{current_dir}}
    docker run --rm {{ if only != '' { '-e E2E_ONLY=' + only } else { '' } }} stoli-e2e:{{php}}-{{laravel}}-{{node}}-{{typescript}}

# Show the next major/minor/patch versions.
release-preview:
    #!/usr/bin/env bash
    set -euo pipefail
    v="$(git tag --list 'v*' --sort=-v:refname | head -n 1)"
    v="${v:-v0.0.0}"
    IFS=. read -r maj min pat <<<"${v#v}"
    echo "current: $v"
    echo "patch:   v$maj.$min.$((pat + 1))"
    echo "minor:   v$maj.$((min + 1)).0"
    echo "major:   v$((maj + 1)).0.0"

release-patch: (release "patch")
release-minor: (release "minor")
release-major: (release "major")

# The latest tag is the single source of truth for the version: composer.json
# carries none and Packagist publishes from the tag.
# Bump it by `level`, run the gates, tag and push.
release level:
    #!/usr/bin/env bash
    set -euo pipefail
    if ! git diff --quiet || ! git diff --cached --quiet; then
        echo "working tree is dirty — commit or stash first" >&2
        exit 1
    fi
    git fetch --tags --quiet
    v="$(git tag --list 'v*' --sort=-v:refname | head -n 1)"
    v="${v:-v0.0.0}"
    IFS=. read -r maj min pat <<<"${v#v}"
    case "{{ level }}" in
        patch) new="$maj.$min.$((pat + 1))" ;;
        minor) new="$maj.$((min + 1)).0" ;;
        major) new="$((maj + 1)).0.0" ;;
        *) echo "unknown level: {{ level }}" >&2; exit 1 ;;
    esac
    echo "releasing $v -> v$new"
    just test
    just analyse
    just e2e
    git tag "v$new"
    git push origin HEAD
    git push origin "v$new"
    echo "released v$new"
