<?php
/**
 * Plugin Name:       Sekisho – CSP Monitor and Manager
 * Description:       Introduce a Content Security Policy without breaking your site: observe in Report-Only mode, receive and review violation reports on the site itself, keep every policy change as a revision, enforce in safe steps, and export the header for Apache or nginx.
 * Version:           0.1.0
 * Requires at least: 7.0
 * Requires PHP:      7.4
 * Author:            mt8
 * Author URI:        https://github.com/mt8
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       sekisho
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho;

defined( 'ABSPATH' ) || exit;

const VERSION     = '0.1.0';
const PLUGIN_FILE = __FILE__;

require_once __DIR__ . '/includes/autoload.php';

register_activation_hook( __FILE__, array( Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Plugin::class, 'deactivate' ) );

// The report endpoint runs before everything else and exits there (§7.1).
add_action( 'plugins_loaded', array( Reports\Report_Endpoint::class, 'maybe_handle' ), 0 );
add_action( 'plugins_loaded', array( Plugin::class, 'boot' ) );
