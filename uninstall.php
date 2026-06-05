<?php
/**
 * Uninstall handler for "CITTA Stripe to iinsight Bridge".
 *
 * WHY a separate file: WordPress runs uninstall.php in an isolated request when
 * a user DELETES (not merely deactivates) the plugin. This is the only place we
 * are permitted to destroy data, and only ever as an explicit, opt-in choice.
 *
 * Behaviour:
 *   - If the "delete data on uninstall" option is enabled, we drop the events
 *     table and remove every option the plugin created.
 *   - Otherwise we leave everything in place so payment history and config
 *     survive a reinstall. For a trauma-informed service, losing records must
 *     never be an accident.
 *
 * NOTE: we deliberately re-declare the option/table names here rather than
 * relying on constants from the main file. WordPress does NOT load the main
 * plugin file during uninstall, so those constants are unavailable. Keeping
 * these strings in sync with the main file is the small price of that isolation.
 *
 * @package CITTA_Stripe_iinsight
 */

// Security: only ever run in the genuine WordPress uninstall context.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// --- Mirror of the names defined in the main plugin file --------------------
// Must match citta-stripe-iinsight.php exactly.
$citta_opt_delete_on_uninstall = 'citta_stripe_delete_on_uninstall';

$citta_all_options = array(
	'citta_stripe_signing_secret',
	'citta_stripe_admin_email',
	'citta_stripe_enable_logging',
	'citta_stripe_enable_emails',
	'citta_stripe_email_subject',
	'citta_stripe_email_body',
	'citta_stripe_iinsight',
	'citta_stripe_delete_on_uninstall',
	'citta_stripe_db_version',
);

// Transients created by the plugin (cached iinsight token).
$citta_all_transients = array(
	'citta_stripe_iinsight_token',
);

$citta_table_basename = 'citta_stripe_events';

// --- Respect the user's choice ---------------------------------------------
// If the opt-in flag is not set, do nothing destructive and bail.
$citta_should_delete = get_option( $citta_opt_delete_on_uninstall, '' );

if ( empty( $citta_should_delete ) || '0' === $citta_should_delete ) {
	return;
}

// --- Drop the events table --------------------------------------------------
global $wpdb;

// Table name is built from our own constant + the trusted wpdb prefix, so there
// is no user input here. The IF EXISTS guard keeps this idempotent.
$citta_table = $wpdb->prefix . $citta_table_basename;

// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- identifier, no user input.
$wpdb->query( "DROP TABLE IF EXISTS {$citta_table}" );

// --- Remove every option we created ----------------------------------------
foreach ( $citta_all_options as $citta_option ) {
	delete_option( $citta_option );
}

// --- Remove transients we created ------------------------------------------
foreach ( $citta_all_transients as $citta_transient ) {
	delete_transient( $citta_transient );
}

// On multisite, options are per-site; a network-wide cleanup would loop over
// sites. We keep this single-site to match the plugin's single-site scope.
