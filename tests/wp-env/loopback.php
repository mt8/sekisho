<?php
/**
 * Plugin Name: Sekisho dev: loopback inside wp-env
 * Description: Development only. wp-env publishes the site on a port of the host (localhost:8888 / :8889), but inside the container the web server listens on port 80, so a loopback request to the site address finds nothing. This connects such requests to the web server's container by its Docker service name and leaves the address and the Host header as they are, so the self-check and Site Health's loopback tests work.
 *
 * @package MT8\Sekisho
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'http_api_curl',
	static function ( $handle ) {
		// The web server's name on the Docker network; it also resolves from the CLI container.
		$services = array(
			8888 => 'wordpress',
			8889 => 'tests-wordpress',
		);
		$connect  = array();
		foreach ( $services as $sekisho_dev_port => $sekisho_dev_service ) {
			foreach ( array( 'localhost', '127.0.0.1' ) as $sekisho_dev_host ) {
				$connect[] = $sekisho_dev_host . ':' . $sekisho_dev_port . ':' . $sekisho_dev_service . ':80';
			}
		}
		curl_setopt( $handle, CURLOPT_CONNECT_TO, $connect ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- The handle WordPress is about to use.
	}
);
