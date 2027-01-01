<?php
/**
 * Lab-only mu-plugin for ui-a11y.spec.js: a cookie switches the text direction
 * to right-to-left, so that core loads its RTL styles. Copy it to mu-plugins
 * for the run and remove it afterwards. Never ship it.
 *
 * @package XNetVN\AgentHubWP
 */

add_action(
	'after_setup_theme',
	static function () {
		if ( 'local' === wp_get_environment_type() && isset( $_COOKIE['xnetvn_a11y_rtl'] ) && isset( $GLOBALS['wp_locale'] ) ) {
			$GLOBALS['wp_locale']->text_direction = 'rtl';
		}
	},
	0
);
