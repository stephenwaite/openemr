<?php

/**
 * Registers the RRMC Charges module's namespace for isolated tests, which run
 * without the module system that normally does it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Care Management Solutions, Inc. <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

$rrmcModuleSrc = dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-rrmc-charges/src/';
if (!is_dir($rrmcModuleSrc)) {
    throw new RuntimeException('oe-module-rrmc-charges source not found at ' . $rrmcModuleSrc);
}
spl_autoload_register(static function (string $class) use ($rrmcModuleSrc): void {
    $prefix = 'Cmsvt\\OpenEMR\\Modules\\RrmcCharges\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $file = $rrmcModuleSrc . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
