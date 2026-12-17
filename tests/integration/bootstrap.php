<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 *
 * Bootstrap for the integration tests: a live Magento with the module installed, found through
 * MAGENTO_ROOT (default /var/www/html), booted the way bin/magento is, then put in the REST area with
 * that area's configuration, as a call to /rest/V1 has it.
 */

declare(strict_types=1);

use Hyva\OrderApiBundles\Test\Integration\BundleStoreCase;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;

$root = getenv('MAGENTO_ROOT') ?: '/var/www/html';
if (!is_file($root . '/app/bootstrap.php')) {
    fwrite(STDERR, "tests: set MAGENTO_ROOT to a Magento install\n");
    // phpcs:ignore Magento2.Security.LanguageConstruct.ExitUsage
    exit(1);
}
require $root . '/app/bootstrap.php';
$loader = require $root . '/vendor/autoload.php';
$loader->addPsr4('Hyva\\OrderApiBundles\\Test\\Integration\\', __DIR__ . '/');
$objectManager = Bootstrap::create($root, $_SERVER)->getObjectManager();
try {
    $objectManager->get(State::class)->setAreaCode('webapi_rest');
} catch (LocalizedException) {
    // already set
}
$objectManager->configure(
    $objectManager->get(ConfigLoaderInterface::class)->load('webapi_rest')
);
BundleStoreCase::boot($objectManager);
