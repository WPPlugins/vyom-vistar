<?php
/**
 * Plugin Name:       Vyom Vistar Leads
 * Description:       Sends the enquiries from your Fluent Forms, Contact Form 7 and WPForms forms to your Vyom Vistar project. Click Connect, sign in, pick a project. No API key and no code.
 * Version:           1.1.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Webora Innovations
 * Author URI:        https://vyomvistar.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       vyom-vistar
 *
 * @package VV_Leads
 */

defined( 'ABSPATH' ) || exit;

define( 'VV_LEADS_VERSION', '1.1.0' );
define( 'VV_LEADS_FILE', __FILE__ );
define( 'VV_LEADS_DIR', plugin_dir_path( __FILE__ ) );

require_once VV_LEADS_DIR . 'includes/class-api.php';
require_once VV_LEADS_DIR . 'includes/class-field-mapper.php';
require_once VV_LEADS_DIR . 'includes/class-queue.php';
require_once VV_LEADS_DIR . 'includes/class-connect.php';
require_once VV_LEADS_DIR . 'includes/class-settings.php';
require_once VV_LEADS_DIR . 'includes/adapters/fluent-forms.php';
require_once VV_LEADS_DIR . 'includes/adapters/contact-form-7.php';
require_once VV_LEADS_DIR . 'includes/adapters/wpforms.php';

register_activation_hook( __FILE__, array( 'VV_Leads_Queue', 'install' ) );
register_deactivation_hook( __FILE__, array( 'VV_Leads_Queue', 'unschedule' ) );

VV_Leads_Queue::init();
VV_Leads_Adapter_Fluent_Forms::init();
VV_Leads_Adapter_Contact_Form_7::init();
VV_Leads_Adapter_WPForms::init();

if ( is_admin() ) {
	VV_Leads_Connect::init();
	VV_Leads_Settings::init();
}
