#!/usr/bin/env bash
set -euo pipefail

DRUPAL_MAJOR="${DRUPAL_MAJOR:-11}"
DRUPAL_CONSTRAINT="${DRUPAL_CONSTRAINT:-^11}"
RUN_COVERAGE="${RUN_COVERAGE:-0}"

if [ ! -f /src/composer.json ]; then
  echo "Error: /src/composer.json not found in mounted module directory." >&2
  exit 1
fi

# Clean /app and copy project files from the read-only mount, excluding generated/cache directories
rm -rf /app/* /app/.[!.]* /app/..?* 2>/dev/null || true

TAR_EXCLUDES=(
  "--exclude=./vendor"
  "--exclude=./composer.lock"
  "--exclude=./.phpunit.cache"
  "--exclude=./reports"
)

# Exclude any local DDEV sandbox directories (e.g. test-env/) created by omnia-dev init
for entry in /src/*; do
  if [ -d "${entry}/.ddev" ]; then
    TAR_EXCLUDES+=("--exclude=./$(basename "${entry}")")
  fi
done

tar -C /src "${TAR_EXCLUDES[@]}" -cf - . | tar -C /app -xf -
cd /app
chmod u+w /app/composer.json 2>/dev/null || true

# Pin drupal/core and drupal/core-dev (and drupal/core-recommended if present) to the requested constraint
echo "==> Pinning drupal/core and drupal/core-dev to ${DRUPAL_CONSTRAINT}"
XDEBUG_MODE=off php -r '
  $file = "/app/composer.json";
  $constraint = getenv("DRUPAL_CONSTRAINT");
  $raw = file_get_contents($file);
  if ($raw === false) {
    fwrite(STDERR, "Error: Failed to read /app/composer.json\n");
    exit(1);
  }

  $data = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
  if (!$data instanceof stdClass) {
    fwrite(STDERR, "Error: /app/composer.json must contain a JSON object.\n");
    exit(1);
  }

  if (!isset($data->require) || !$data->require instanceof stdClass) {
    $data->require = new stdClass();
  }
  if (!isset($data->{"require-dev"}) || !$data->{"require-dev"} instanceof stdClass) {
    $data->{"require-dev"} = new stdClass();
  }

  if (isset($data->{"require-dev"}->{"drupal/core"}) && !isset($data->require->{"drupal/core"})) {
    $data->{"require-dev"}->{"drupal/core"} = $constraint;
  } else {
    $data->require->{"drupal/core"} = $constraint;
  }

  if (isset($data->require->{"drupal/core-dev"}) && !isset($data->{"require-dev"}->{"drupal/core-dev"})) {
    $data->require->{"drupal/core-dev"} = $constraint;
  } else {
    $data->{"require-dev"}->{"drupal/core-dev"} = $constraint;
  }

  foreach (["require", "require-dev"] as $section) {
    if (isset($data->{$section}->{"drupal/core-recommended"})) {
      $data->{$section}->{"drupal/core-recommended"} = $constraint;
    }
  }

  $encoded = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
  if (file_put_contents($file, $encoded) === false) {
    fwrite(STDERR, "Error: Failed to write /app/composer.json\n");
    exit(1);
  }
'

echo "==> Installing dependencies (PHP $(XDEBUG_MODE=off php -r 'echo PHP_VERSION;'), Drupal ${DRUPAL_MAJOR}: ${DRUPAL_CONSTRAINT})"
XDEBUG_MODE=off composer update --prefer-dist --no-interaction --no-progress

PHPUNIT_BIN="./vendor/bin/phpunit"
if [ ! -x "${PHPUNIT_BIN}" ]; then
  echo "Error: ${PHPUNIT_BIN} was not found after composer update." >&2
  exit 1
fi

# Detect whether the caller passed an explicit PHPUnit configuration flag
USER_PASSED_CONFIG=0
for arg in "$@"; do
  case "${arg}" in
    -c|--configuration|--configuration=*)
      USER_PASSED_CONFIG=1
      break
      ;;
  esac
done

PHPUNIT_CMD=("${PHPUNIT_BIN}")

if [ "${USER_PASSED_CONFIG}" -eq 0 ]; then
  CONFIG_FILE=""
  if [ "${DRUPAL_MAJOR}" = "10" ]; then
    if [ -f "phpunit.d10.xml" ]; then
      CONFIG_FILE="phpunit.d10.xml"
    elif [ -f "phpunit.xml" ]; then
      CONFIG_FILE="phpunit.xml"
    elif [ -f "phpunit.xml.dist" ]; then
      CONFIG_FILE="phpunit.xml.dist"
    fi
  else
    if [ -f "phpunit.xml" ]; then
      CONFIG_FILE="phpunit.xml"
    elif [ -f "phpunit.xml.dist" ]; then
      CONFIG_FILE="phpunit.xml.dist"
    fi
  fi

  if [ -n "${CONFIG_FILE}" ]; then
    PHPUNIT_CMD+=("-c" "${CONFIG_FILE}")
  fi
fi

if [ "${RUN_COVERAGE}" = "1" ]; then
  export XDEBUG_MODE=coverage
else
  export XDEBUG_MODE=off
  PHPUNIT_CMD+=("--no-coverage")
fi

if [ "$#" -gt 0 ]; then
  PHPUNIT_CMD+=("$@")
fi

echo "==> Running: ${PHPUNIT_CMD[*]} (XDEBUG_MODE=${XDEBUG_MODE})"
exec "${PHPUNIT_CMD[@]}"
