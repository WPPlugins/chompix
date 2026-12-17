<?php
/**
 * Desinstalación: WordPress incluye este fichero al borrar el plugin.
 *
 * @package Chompix
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/src/Converter.php';
require_once __DIR__ . '/src/Settings.php';
require_once __DIR__ . '/src/Rewrite.php';
require_once __DIR__ . '/src/Bulk.php';
require_once __DIR__ . '/src/Uninstaller.php';

Chompix\Uninstaller::run();
