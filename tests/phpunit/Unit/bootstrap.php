<?php
/**
 * Unit test bootstrap: loads the classes with minimal WordPress stubs (no WordPress).
 *
 * @package MT8\Sekisho
 */

require_once dirname( __DIR__, 3 ) . '/vendor/autoload.php';

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'WEEK_IN_SECONDS', 604800 );

require_once __DIR__ . '/stubs.php';
require_once dirname( __DIR__, 3 ) . '/includes/autoload.php';
