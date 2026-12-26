<?php
/**
 * Constants PHPStan needs to analyse the plugin outside WordPress.
 *
 * @package CordWP
 */

define( 'CORDWP_VERSION', '0.0.0' );
define( 'CORDWP_FILE', __DIR__ . '/../cordwp.php' );
define( 'CORDWP_DIR', dirname( __DIR__ ) . '/' );
define( 'WP_UNINSTALL_PLUGIN', 'cordwp/cordwp.php' );
