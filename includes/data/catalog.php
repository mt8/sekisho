<?php
/**
 * Bundled catalog of known services and the sources each one needs, by directive (§8.2).
 *
 * Each entry: `label`, optional `note` (shown with the bundle) and `sources`
 * (directive => list of source expressions). A reported source matches a service when it
 * matches one of the service's sources (in any directive), wildcards included.
 * Filter: `sekisho_catalog`.
 *
 * @package MT8\Sekisho
 */

defined( 'ABSPATH' ) || exit;

return array(
	'google-fonts'             => array(
		'label'   => 'Google Fonts',
		'sources' => array(
			'style-src' => array( 'https://fonts.googleapis.com' ),
			'font-src'  => array( 'https://fonts.gstatic.com' ),
		),
	),
	'google-analytics'         => array(
		'label'   => 'Google Analytics 4 / Google Tag Manager',
		'note'    => 'Analytics sends to regional hosts that appear rarely and late; the wildcards cover them.',
		'sources' => array(
			'script-src'  => array( 'https://*.googletagmanager.com' ),
			'img-src'     => array( 'https://*.google-analytics.com', 'https://*.googletagmanager.com' ),
			'connect-src' => array( 'https://*.google-analytics.com', 'https://*.analytics.google.com', 'https://*.googletagmanager.com' ),
		),
	),
	'google-maps-api'          => array(
		'label'   => 'Google Maps (JavaScript API)',
		'sources' => array(
			'script-src'  => array( 'https://maps.googleapis.com' ),
			'img-src'     => array( 'https://maps.googleapis.com', 'https://maps.gstatic.com', 'https://*.ggpht.com' ),
			'connect-src' => array( 'https://maps.googleapis.com' ),
			'style-src'   => array( 'https://fonts.googleapis.com' ),
			'font-src'    => array( 'https://fonts.gstatic.com' ),
		),
	),
	'google-maps-embed'        => array(
		'label'   => 'Google Maps (embed)',
		'sources' => array(
			'frame-src' => array( 'https://www.google.com', 'https://maps.google.com' ),
		),
	),
	'youtube'                  => array(
		'label'   => 'YouTube embeds',
		'sources' => array(
			'frame-src'  => array( 'https://www.youtube.com', 'https://www.youtube-nocookie.com' ),
			'script-src' => array( 'https://www.youtube.com' ),
			'img-src'    => array( 'https://i.ytimg.com' ),
		),
	),
	'vimeo'                    => array(
		'label'   => 'Vimeo embeds',
		'sources' => array(
			'frame-src'  => array( 'https://player.vimeo.com' ),
			'script-src' => array( 'https://player.vimeo.com' ),
			'img-src'    => array( 'https://i.vimeocdn.com' ),
		),
	),
	'gravatar'                 => array(
		'label'   => 'Gravatar',
		'note'    => 'Avatars in comments and in the admin bar for logged-in users.',
		'sources' => array(
			'img-src' => array( 'https://secure.gravatar.com', 'https://*.gravatar.com' ),
		),
	),
	'recaptcha'                => array(
		'label'   => 'Google reCAPTCHA',
		'sources' => array(
			'script-src'  => array( 'https://www.google.com', 'https://www.gstatic.com' ),
			'frame-src'   => array( 'https://www.google.com', 'https://recaptcha.google.com' ),
			'connect-src' => array( 'https://www.google.com' ),
		),
	),
	'turnstile'                => array(
		'label'   => 'Cloudflare Turnstile',
		'sources' => array(
			'script-src'  => array( 'https://challenges.cloudflare.com' ),
			'frame-src'   => array( 'https://challenges.cloudflare.com' ),
			'connect-src' => array( 'https://challenges.cloudflare.com' ),
		),
	),
	'cloudflare-web-analytics' => array(
		'label'   => 'Cloudflare Web Analytics',
		'sources' => array(
			'script-src'  => array( 'https://static.cloudflareinsights.com' ),
			'connect-src' => array( 'https://cloudflareinsights.com' ),
		),
	),
	'jsdelivr'                 => array(
		'label'   => 'jsDelivr CDN',
		'note'    => 'A shared host: it serves scripts that other people publish. Allowing it in script-src needs a note; hosting the file on this site is safer.',
		'sources' => array(
			'script-src' => array( 'https://cdn.jsdelivr.net' ),
			'style-src'  => array( 'https://cdn.jsdelivr.net' ),
			'font-src'   => array( 'https://cdn.jsdelivr.net' ),
		),
	),
	'cdnjs'                    => array(
		'label'   => 'cdnjs',
		'note'    => 'A shared host: it serves scripts that other people publish. Allowing it in script-src needs a note; hosting the file on this site is safer.',
		'sources' => array(
			'script-src' => array( 'https://cdnjs.cloudflare.com' ),
			'style-src'  => array( 'https://cdnjs.cloudflare.com' ),
			'font-src'   => array( 'https://cdnjs.cloudflare.com' ),
		),
	),
	'unpkg'                    => array(
		'label'   => 'unpkg',
		'note'    => 'A shared host: it serves scripts that other people publish. Allowing it in script-src needs a note; hosting the file on this site is safer.',
		'sources' => array(
			'script-src' => array( 'https://unpkg.com' ),
			'style-src'  => array( 'https://unpkg.com' ),
		),
	),
	'google-hosted-libraries'  => array(
		'label'   => 'Google Hosted Libraries',
		'note'    => 'A shared host: it serves scripts that other people publish. Allowing it in script-src needs a note; hosting the file on this site is safer.',
		'sources' => array(
			'script-src' => array( 'https://ajax.googleapis.com' ),
			'style-src'  => array( 'https://ajax.googleapis.com' ),
		),
	),
	'jquery-cdn'               => array(
		'label'   => 'jQuery CDN',
		'sources' => array(
			'script-src' => array( 'https://code.jquery.com' ),
			'style-src'  => array( 'https://code.jquery.com' ),
		),
	),
	'font-awesome'             => array(
		'label'   => 'Font Awesome (kits and CDN)',
		'sources' => array(
			'script-src'  => array( 'https://kit.fontawesome.com' ),
			'style-src'   => array( 'https://use.fontawesome.com', 'https://ka-f.fontawesome.com' ),
			'font-src'    => array( 'https://use.fontawesome.com', 'https://ka-f.fontawesome.com' ),
			'connect-src' => array( 'https://ka-f.fontawesome.com' ),
		),
	),
	'adobe-fonts'              => array(
		'label'   => 'Adobe Fonts (Typekit)',
		'sources' => array(
			'style-src' => array( 'https://use.typekit.net', 'https://p.typekit.net' ),
			'font-src'  => array( 'https://use.typekit.net' ),
			'img-src'   => array( 'https://p.typekit.net' ),
		),
	),
	'wordpress-emoji'          => array(
		'label'   => 'WordPress emoji images',
		'note'    => 'WordPress core loads emoji images from s.w.org when the browser cannot draw an emoji.',
		'sources' => array(
			'img-src' => array( 'https://s.w.org' ),
		),
	),
	'jetpack'                  => array(
		'label'   => 'Jetpack / WordPress.com (stats and image CDN)',
		'sources' => array(
			'script-src' => array( 'https://stats.wp.com' ),
			'img-src'    => array( 'https://pixel.wp.com', 'https://i0.wp.com', 'https://i1.wp.com', 'https://i2.wp.com' ),
		),
	),
);
