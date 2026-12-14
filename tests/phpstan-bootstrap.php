<?php
/**
 * Constants PHPStan needs to analyse the plugin outside WordPress.
 *
 * @package TetherPress
 */

define( 'TETHERPRESS_VERSION', '0.0.0' );
define( 'TETHERPRESS_FILE', __DIR__ . '/../tetherpress.php' );
define( 'TETHERPRESS_DIR', dirname( __DIR__ ) . '/' );
define( 'WP_UNINSTALL_PLUGIN', 'tetherpress/tetherpress.php' );
