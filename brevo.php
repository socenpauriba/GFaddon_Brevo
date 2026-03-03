<?php
/*
Plugin Name: Gravity Forms Brevo Add-On
Plugin URI: https://github.com/socenpauriba/Brevo_CFaddon
Description: A Gravity Forms add-on to sync form submissions to Brevo (formerly Sendinblue)
Version: 1.0.0
Author: Nuvol.cat
Author URI: https://nuvol.cat

------------------------------------------------------------------------
Copyright 2012-2016 Rocketgenius Inc.

This program is free software; you can redistribute it and/or modify
it under the terms of the GNU General Public License as published by
the Free Software Foundation; either version 2 of the License, or
(at your option) any later version.

This program is distributed in the hope that it will be useful,
but WITHOUT ANY WARRANTY; without even the implied warranty of
MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
GNU General Public License for more details.

You should have received a copy of the GNU General Public License
along with this program; if not, write to the Free Software
Foundation, Inc., 59 Temple Place, Suite 330, Boston, MA 02111-1307 USA
*/

define( 'GF_BREVO_ADDON_VERSION', '1.0.0' );

add_action( 'gform_loaded', array( 'GF_Brevo_AddOn_Bootstrap', 'load' ), 5 );

class GF_Brevo_AddOn_Bootstrap {

	public static function load() {

		if ( ! method_exists( 'GFForms', 'include_feed_addon_framework' ) ) {
			return;
		}

		require_once( 'class-gfbrevoaddon.php' );

		GFAddOn::register( 'GFBrevoAddOn' );
	}

}

function gf_brevo_addon() {
	return GFBrevoAddOn::get_instance();
}
