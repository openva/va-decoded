<?php

/**
 * Bootstrap for va-decoded's PHPUnit tests, which build on statedecoded's test harness.
 *
 * The tests run against a statedecoded checkout, the way that the site is deployed: statedecoded's
 * own bootstrap loads its configuration, functions, and autoloader (and refuses to run anywhere but
 * a test environment), and then this repository's State class is loaded in place of statedecoded's.
 *
 * Environment variables:
 *
 *   STATEDECODED_DIR     A statedecoded checkout, with its Composer dependencies installed.
 *                        Defaults to a "statedecoded" directory beside this repository, which is
 *                        where both CI and a typical local setup put it.
 *   STATEDECODED_CONFIG  The test configuration, as for statedecoded's own tests (see
 *                        includes/test/README.md in statedecoded).
 *
 * See tests/README.md.
 */

$statedecoded_dir = rtrim(getenv('STATEDECODED_DIR') ?: dirname(__DIR__, 2) . '/statedecoded', '/');

if (!is_file($statedecoded_dir . '/includes/test/bootstrap.php')) {
    echo "\nCan't find statedecoded at $statedecoded_dir. Set STATEDECODED_DIR.\n\n";
    exit(1);
}

require_once $statedecoded_dir . '/includes/test/bootstrap.php';

/*
 * Deploys copy class.Virginia.inc.php over statedecoded's class.State.inc.php. Loading it here,
 * before anything refers to the State class, does the same thing: the autoloader never loads
 * statedecoded's.
 */
require_once dirname(__DIR__) . '/includes/class.Virginia.inc.php';
