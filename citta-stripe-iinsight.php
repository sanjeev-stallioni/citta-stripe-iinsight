<?php
/**
 * Plugin Name:       CITTA Stripe to iinsight Bridge
 * Plugin URI:        https://stallioni.com/
 * Description:       Receives Stripe payment webhooks, verifies them, logs each event, emails the team, and exposes a clearly-marked placeholder for the future iinsight case-creation API call (Phase 2).
 * Version:           1.1.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Stallioni Net Solutions
 * Author URI:        https://stallioni.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       citta-stripe-iinsight
 *
 * -----------------------------------------------------------------------------
 * WHY THIS PLUGIN EXISTS
 * -----------------------------------------------------------------------------
 * CITTA is a trauma-informed NDIS recovery service. Customers buy programs via
 * Stripe Payment Links. When a payment succeeds we want a reliable, auditable
 * bridge that (a) records the payment, (b) tells the team, and (c) will later
 * create a client "case" in iinsight automatically. This plugin owns steps
 * (a) and (b) today, and leaves a single, obvious seam for (c) in Phase 2.
 *
 * The whole thing lives in one file on purpose: the surface area is small,
 * it is easy to audit for a trauma-informed organisation that values calm,
 * predictable systems, and there is nothing here that benefits from a build
 * step or autoloader.
 * -----------------------------------------------------------------------------
 */

// Abort if WordPress did not load us — never allow direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* =============================================================================
 * SECTION 1 — CONSTANTS
 * -----------------------------------------------------------------------------
 * Everything that is "configuration about the plugin itself" (as opposed to
 * user-editable settings) lives here so there is a single source of truth.
 * Option keys are namespaced with `citta_stripe_` to avoid colliding with any
 * other plugin in the wp_options table.
 * ============================================================================= */

define( 'CITTA_STRIPE_VERSION', '1.1.0' );

// File path + URL helpers (kept even in a single-file plugin for future assets).
define( 'CITTA_STRIPE_FILE', __FILE__ );

// REST API namespace + route. The full public URL therefore becomes:
//   https://example.com/wp-json/citta/v1/stripe-webhook
define( 'CITTA_STRIPE_REST_NAMESPACE', 'citta/v1' );
define( 'CITTA_STRIPE_REST_ROUTE', '/stripe-webhook' );

// Database table (without the wpdb prefix — we add the prefix at runtime).
define( 'CITTA_STRIPE_TABLE_BASENAME', 'citta_stripe_events' );

// Option keys. One option per setting keeps the Settings API code obvious and
// makes uninstall cleanup explicit.
define( 'CITTA_STRIPE_OPT_SIGNING_SECRET', 'citta_stripe_signing_secret' );
define( 'CITTA_STRIPE_OPT_ADMIN_EMAIL', 'citta_stripe_admin_email' );
define( 'CITTA_STRIPE_OPT_ENABLE_LOGGING', 'citta_stripe_enable_logging' );
define( 'CITTA_STRIPE_OPT_ENABLE_EMAILS', 'citta_stripe_enable_emails' );
define( 'CITTA_STRIPE_OPT_EMAIL_SUBJECT', 'citta_stripe_email_subject' );
define( 'CITTA_STRIPE_OPT_EMAIL_BODY', 'citta_stripe_email_body' );
define( 'CITTA_STRIPE_OPT_DELETE_ON_UNINSTALL', 'citta_stripe_delete_on_uninstall' );
define( 'CITTA_STRIPE_OPT_DB_VERSION', 'citta_stripe_db_version' );

// Phase 2 — iinsight integration. All iinsight settings live in ONE array
// option (there are ~11 of them) so saving, sanitising, and uninstall cleanup
// stay simple. The cached access token lives in a transient.
define( 'CITTA_STRIPE_OPT_IIN', 'citta_stripe_iinsight' );
define( 'CITTA_STRIPE_IIN_TOKEN_TRANSIENT', 'citta_stripe_iinsight_token' );

// iinsight base URLs per environment (from the API docs).
define( 'CITTA_STRIPE_IIN_URL_UAT', 'https://api-aus-uat.iinsightonline.com' );
define( 'CITTA_STRIPE_IIN_URL_PROD', 'https://api-aus.iinsightonline.com' );

// Settings API group + page slugs.
define( 'CITTA_STRIPE_SETTINGS_GROUP', 'citta_stripe_settings_group' );
define( 'CITTA_STRIPE_SETTINGS_PAGE', 'citta-stripe-settings' );
define( 'CITTA_STRIPE_LOG_PAGE', 'citta-stripe-log' );

// Default recipient for admin notifications. Intentionally left blank so no
// address is hardcoded — set it under Settings -> CITTA Stripe before going
// live. If this is empty, the notification email is skipped (and logged) until
// an address is configured.
define( 'CITTA_STRIPE_DEFAULT_ADMIN_EMAIL', '' );

// Stripe tolerance window, in seconds, for the timestamp in the signature
// header. Stripe's own libraries default to 5 minutes; we match that to reject
// very old (replayed) requests while tolerating modest clock skew.
define( 'CITTA_STRIPE_SIGNATURE_TOLERANCE', 300 );

// Prefix used on every error_log() line so the team can grep the debug log.
define( 'CITTA_STRIPE_LOG_PREFIX', '[CITTA Stripe] ' );

/* =============================================================================
 * SECTION 2 — SMALL HELPERS
 * -----------------------------------------------------------------------------
 * Tiny, dependency-free utilities used across the plugin. Keeping them grouped
 * means the "interesting" code below reads cleanly.
 * ============================================================================= */

/**
 * Return the fully-prefixed events table name.
 *
 * WHY: the wpdb prefix is only known at runtime (it can differ per site, and
 * differs in multisite), so we never hard-code it into a constant.
 *
 * @return string Fully-qualified table name, e.g. "wp_citta_stripe_events".
 */
function citta_stripe_table_name() {
	global $wpdb;
	return $wpdb->prefix . CITTA_STRIPE_TABLE_BASENAME;
}

/**
 * Write a namespaced line to the WordPress debug log.
 *
 * WHY: a single choke-point means every message is consistently prefixed and
 * we never accidentally echo secrets. Callers must NOT pass the signing secret
 * or raw card data here.
 *
 * @param string $message Human-readable message (already free of secrets).
 * @return void
 */
function citta_stripe_log( $message ) {
	// Respect the site's debug configuration — error_log() is a no-op for the
	// operator if logging is off, but we still guard to avoid noise.
	error_log( CITTA_STRIPE_LOG_PREFIX . $message );
}

/**
 * Map an internal program identifier to its human-readable program name.
 *
 * WHY: Stripe metadata carries a terse machine key ("foundation") but every
 * human-facing surface (email subject, log table) should show CITTA's real
 * program names. Unknown keys fall back to a sensible label rather than blank.
 *
 * @param string $program_key Machine key from payment_intent.metadata.program.
 * @return string Human-readable program name.
 */
function citta_stripe_program_label( $program_key ) {
	$map = array(
		'foundation'         => 'Citta Foundation Program',
		'integration_circle' => 'Citta Integration Circle',
	);

	$program_key = is_string( $program_key ) ? strtolower( trim( $program_key ) ) : '';

	if ( isset( $map[ $program_key ] ) ) {
		return $map[ $program_key ];
	}

	// Unknown/empty: show something honest rather than an empty cell.
	return $program_key !== '' ? $program_key : 'Unknown Program';
}

/**
 * Read a boolean-ish option and return a real bool.
 *
 * WHY: checkboxes are stored as "1"/"" — centralising the cast avoids subtle
 * truthiness bugs scattered through the code.
 *
 * @param string $option_key  Option name.
 * @param bool   $default     Value to use when the option has never been saved.
 * @return bool
 */
function citta_stripe_option_bool( $option_key, $default = true ) {
	$value = get_option( $option_key, $default ? '1' : '' );
	return ! empty( $value ) && '0' !== $value;
}

/* =============================================================================
 * SECTION 3 — ACTIVATION / DEACTIVATION
 * -----------------------------------------------------------------------------
 * Activation creates the table and seeds defaults. Deactivation deliberately
 * does almost nothing — we never destroy logs or config when an admin merely
 * toggles the plugin off. Destructive cleanup lives only in uninstall.php.
 * ============================================================================= */

register_activation_hook( CITTA_STRIPE_FILE, 'citta_stripe_activate' );
register_deactivation_hook( CITTA_STRIPE_FILE, 'citta_stripe_deactivate' );

/**
 * Plugin activation: create the events table and seed default options.
 *
 * @return void
 */
function citta_stripe_activate() {
	citta_stripe_create_table();

	// Seed the admin email only if it has never been set, so reactivating the
	// plugin doesn't clobber a custom address the team configured earlier.
	if ( false === get_option( CITTA_STRIPE_OPT_ADMIN_EMAIL, false ) ) {
		add_option( CITTA_STRIPE_OPT_ADMIN_EMAIL, CITTA_STRIPE_DEFAULT_ADMIN_EMAIL );
	}

	// Logging and emails default to ON — the whole point of the plugin is to
	// record and notify. add_option() is a no-op if the key already exists.
	add_option( CITTA_STRIPE_OPT_ENABLE_LOGGING, '1' );
	add_option( CITTA_STRIPE_OPT_ENABLE_EMAILS, '1' );

	// "Delete data on uninstall" defaults to OFF: a trauma-informed service
	// values its records; deleting them must be a deliberate, opt-in choice.
	add_option( CITTA_STRIPE_OPT_DELETE_ON_UNINSTALL, '' );
}

/**
 * Create (or migrate) the events table using dbDelta().
 *
 * WHY dbDelta: it compares the desired schema against what exists and issues
 * only the needed ALTERs, making this safe to run on every activation and on
 * version bumps.
 *
 * @return void
 */
function citta_stripe_create_table() {
	global $wpdb;

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$table_name      = citta_stripe_table_name();
	$charset_collate = $wpdb->get_charset_collate();

	// NOTE on dbDelta formatting quirks (they are real and unforgiving):
	//  - two spaces between PRIMARY KEY and the column,
	//  - each field on its own line,
	//  - KEY definitions use lowercase "key".
	// The UNIQUE constraint on payment_intent_id is what enforces idempotency
	// at the database level even if two webhooks race.
	$sql = "CREATE TABLE {$table_name} (
		id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
		payment_intent_id VARCHAR(255) NOT NULL,
		event_id VARCHAR(255) DEFAULT NULL,
		event_type VARCHAR(100) DEFAULT NULL,
		amount DECIMAL(10,2) DEFAULT NULL,
		currency VARCHAR(10) DEFAULT NULL,
		customer_name VARCHAR(255) DEFAULT NULL,
		customer_email VARCHAR(255) DEFAULT NULL,
		customer_phone VARCHAR(50) DEFAULT NULL,
		program VARCHAR(100) DEFAULT NULL,
		raw_payload LONGTEXT,
		iinsight_case_id VARCHAR(255) DEFAULT NULL,
		iinsight_status VARCHAR(50) DEFAULT 'pending',
		created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
		PRIMARY KEY  (id),
		UNIQUE KEY payment_intent_id (payment_intent_id),
		KEY created_at (created_at)
	) {$charset_collate};";

	dbDelta( $sql );

	// Record the schema version so future upgrades can branch on it.
	update_option( CITTA_STRIPE_OPT_DB_VERSION, CITTA_STRIPE_VERSION );
}

/**
 * Plugin deactivation.
 *
 * WHY this is almost empty: hooks added via add_action() during a normal page
 * load are not persisted, so there is nothing to "deregister". We intentionally
 * keep the table and all options. Flushing rewrite rules is the one courteous
 * cleanup — our REST route registration no longer runs once we're inactive.
 *
 * @return void
 */
function citta_stripe_deactivate() {
	flush_rewrite_rules();
}

/* =============================================================================
 * SECTION 4 — REST WEBHOOK ENDPOINT
 * -----------------------------------------------------------------------------
 * Registers POST /wp-json/citta/v1/stripe-webhook. Stripe authenticates with
 * its own signature scheme, NOT with WordPress auth, so permission_callback is
 * __return_true and we do the real verification inside the handler.
 * ============================================================================= */

add_action( 'rest_api_init', 'citta_stripe_register_routes' );

/**
 * Register the Stripe webhook REST route.
 *
 * @return void
 */
function citta_stripe_register_routes() {
	register_rest_route(
		CITTA_STRIPE_REST_NAMESPACE,
		CITTA_STRIPE_REST_ROUTE,
		array(
			'methods'  => 'POST', // Stripe only ever POSTs; reject everything else.
			'callback' => 'citta_stripe_handle_webhook',
			// Stripe cannot present a WP cookie/nonce, so auth happens via the
			// signature check inside the callback, not here.
			'permission_callback' => '__return_true',
		)
	);
}

/**
 * Build the public webhook URL (shown on the settings page for copy/paste).
 *
 * @return string Absolute URL to the webhook endpoint.
 */
function citta_stripe_webhook_url() {
	return rest_url( CITTA_STRIPE_REST_NAMESPACE . CITTA_STRIPE_REST_ROUTE );
}

/**
 * Main webhook handler.
 *
 * Order of operations is security-critical:
 *   1. Read the RAW body (signature is computed over raw bytes, not parsed JSON).
 *   2. Verify the Stripe signature BEFORE trusting any field.
 *   3. Only then parse, filter by event type, check idempotency, log, email.
 *
 * Return codes are chosen so Stripe behaves sensibly:
 *   200 — handled or safely ignored (Stripe stops retrying).
 *   400 — malformed request (bad JSON / missing fields).
 *   401 — signature missing or invalid (someone is forging requests).
 *   500 — our own unexpected failure (Stripe will retry later, which we want).
 *
 * @param WP_REST_Request $request Incoming REST request.
 * @return WP_REST_Response
 */
function citta_stripe_handle_webhook( WP_REST_Request $request ) {
	// --- 1. Raw payload + signature header --------------------------------
	// get_body() returns the exact bytes WordPress received. We must verify
	// against THESE bytes; re-encoding parsed JSON would change them and break
	// the HMAC comparison.
	$payload    = $request->get_body();
	$sig_header = $request->get_header( 'stripe_signature' ); // "Stripe-Signature"

	if ( empty( $payload ) ) {
		citta_stripe_log( 'Rejected webhook: empty body.' );
		return new WP_REST_Response( array( 'error' => 'Empty request body.' ), 400 );
	}

	$signing_secret = get_option( CITTA_STRIPE_OPT_SIGNING_SECRET, '' );

	if ( empty( $signing_secret ) ) {
		// Misconfiguration, not an attack. 500 invites Stripe to retry, by
		// which time the admin will hopefully have pasted the secret in.
		citta_stripe_log( 'Webhook received but no signing secret is configured. Configure it under Settings -> CITTA Stripe.' );
		return new WP_REST_Response( array( 'error' => 'Webhook not configured.' ), 500 );
	}

	// --- 2. Signature verification (the security gate) --------------------
	if ( ! citta_stripe_verify_signature( $payload, $sig_header, $signing_secret ) ) {
		// We log the failure but NEVER log the secret or the header contents.
		citta_stripe_log( 'Rejected webhook: invalid or missing Stripe signature.' );
		return new WP_REST_Response( array( 'error' => 'Invalid signature.' ), 401 );
	}

	// --- 3. Parse the (now trusted) payload -------------------------------
	$event = json_decode( $payload, true );

	if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $event ) ) {
		citta_stripe_log( 'Rejected webhook: payload was not valid JSON.' );
		return new WP_REST_Response( array( 'error' => 'Invalid JSON.' ), 400 );
	}

	$event_type = isset( $event['type'] ) ? $event['type'] : '';
	$event_id   = isset( $event['id'] ) ? $event['id'] : '';

	// --- 4. Filter by event type -----------------------------------------
	// We drive off `checkout.session.completed` rather than
	// `payment_intent.succeeded` on purpose: the program identifier is set as
	// metadata on the Stripe Payment Link, and Stripe copies that metadata onto
	// the Checkout Session — NOT onto the PaymentIntent. The session payload
	// also carries customer_details (name/email/phone) and amount_total, so it
	// has everything we need in one event. Any other event (including
	// payment_intent.succeeded) is acknowledged with ignored:true so Stripe
	// stops retrying and we never double-process the same payment.
	if ( 'checkout.session.completed' !== $event_type ) {
		return new WP_REST_Response(
			array(
				'ok'      => true,
				'ignored' => true,
			),
			200
		);
	}

	// From here on a thrown exception is OUR fault, so wrap in try/catch and
	// translate to a 500 (which asks Stripe to retry) only for genuinely
	// unexpected problems. Expected partial failures are handled inline and
	// still return 200 (see below) so Stripe doesn't hammer us with retries.
	try {
		return citta_stripe_process_checkout_session( $event, $event_id, $event_type, $payload );
	} catch ( \Throwable $e ) {
		// \Throwable catches both Exception and Error on PHP 7+.
		citta_stripe_log( 'Unexpected error processing webhook: ' . $e->getMessage() );
		return new WP_REST_Response( array( 'error' => 'Server error.' ), 500 );
	}
}

/**
 * Verify a Stripe webhook signature.
 *
 * Stripe sends a header shaped like:
 *   t=1610000000,v1=abc123...,v1=def456...
 * The signed message is `timestamp + "." + raw_payload`, HMAC-SHA256'd with the
 * endpoint's signing secret. We:
 *   - parse out the timestamp and all v1 signatures,
 *   - recompute the expected signature,
 *   - compare with hash_equals() (constant-time, defeats timing attacks),
 *   - reject timestamps outside our tolerance window (replay protection).
 *
 * @param string      $payload        Raw request body.
 * @param string|null $sig_header     Value of the Stripe-Signature header.
 * @param string      $signing_secret The whsec_... secret from settings.
 * @return bool True only if a valid, in-window signature is present.
 */
function citta_stripe_verify_signature( $payload, $sig_header, $signing_secret ) {
	if ( empty( $sig_header ) || ! is_string( $sig_header ) ) {
		return false;
	}

	// Parse "t=...,v1=...,v1=..." into a timestamp and a list of v1 signatures.
	$timestamp  = null;
	$signatures = array();

	foreach ( explode( ',', $sig_header ) as $part ) {
		$pair = explode( '=', trim( $part ), 2 );
		if ( 2 !== count( $pair ) ) {
			continue;
		}
		list( $key, $value ) = $pair;
		if ( 't' === $key ) {
			$timestamp = $value;
		} elseif ( 'v1' === $key ) {
			$signatures[] = $value;
		}
	}

	if ( null === $timestamp || empty( $signatures ) ) {
		return false;
	}

	// Replay protection: reject anything outside the tolerance window. We use
	// abs() so both far-past (replays) and far-future (clock-skew/forged)
	// timestamps are rejected.
	if ( abs( time() - (int) $timestamp ) > CITTA_STRIPE_SIGNATURE_TOLERANCE ) {
		citta_stripe_log( 'Signature timestamp outside tolerance window; rejecting as possible replay.' );
		return false;
	}

	// Recompute the expected signature over the EXACT bytes Stripe signed.
	$signed_payload     = $timestamp . '.' . $payload;
	$expected_signature = hash_hmac( 'sha256', $signed_payload, $signing_secret );

	// A webhook may carry more than one valid signature (during secret
	// rotation). Accept if ANY presented v1 matches, using constant-time
	// comparison to avoid leaking information through timing.
	foreach ( $signatures as $candidate ) {
		if ( hash_equals( $expected_signature, $candidate ) ) {
			return true;
		}
	}

	return false;
}

/* =============================================================================
 * SECTION 5 — PAYMENT PROCESSING
 * -----------------------------------------------------------------------------
 * Extract the fields we care about, enforce idempotency, persist, notify, and
 * hand off to the Phase 2 seam. Everything in here runs only AFTER the
 * signature has been verified, so the data is trustworthy (but still sanitised
 * before it touches the database).
 * ============================================================================= */

/**
 * Process a verified checkout.session.completed event.
 *
 * @param array  $event      Decoded Stripe event.
 * @param string $event_id   Stripe event id (evt_...).
 * @param string $event_type Event type string.
 * @param string $payload    Raw JSON payload (stored verbatim for debugging).
 * @return WP_REST_Response
 */
function citta_stripe_process_checkout_session( $event, $event_id, $event_type, $payload ) {
	// The checkout.session object lives under data.object for this event type.
	$session = isset( $event['data']['object'] ) ? $event['data']['object'] : array();

	if ( empty( $session ) || empty( $session['id'] ) ) {
		citta_stripe_log( 'checkout.session.completed had no usable data.object; ignoring.' );
		// Malformed-but-signed: returning 400 would make Stripe retry forever,
		// so we accept it as "handled" and move on.
		return new WP_REST_Response(
			array(
				'ok'      => true,
				'ignored' => true,
			),
			200
		);
	}

	// A Checkout Session can complete WITHOUT being paid (e.g. delayed/async
	// payment methods, where money settles later via
	// checkout.session.async_payment_succeeded). Only act on genuinely paid
	// sessions so we never email/log — or, in Phase 2, create a case — for a
	// payment that has not actually cleared.
	$payment_status = isset( $session['payment_status'] ) ? $session['payment_status'] : '';
	if ( 'paid' !== $payment_status ) {
		return new WP_REST_Response(
			array(
				'ok'      => true,
				'ignored' => true,
				'reason'  => 'unpaid_session',
			),
			200
		);
	}

	// Pull out the fields we store. Helper does all the digging + sanitising.
	$data = citta_stripe_extract_event_data( $session, $event_id, $event_type );

	$logging_enabled = citta_stripe_option_bool( CITTA_STRIPE_OPT_ENABLE_LOGGING, true );

	// --- Idempotency ------------------------------------------------------
	// Stripe guarantees AT-LEAST-once delivery, so duplicates are normal, not
	// exceptional. If we've already recorded this payment_intent, acknowledge
	// and stop — we must not email the team twice or double-create a case.
	if ( $logging_enabled && citta_stripe_event_exists( $data['payment_intent_id'] ) ) {
		return new WP_REST_Response(
			array(
				'ok'        => true,
				'duplicate' => true,
			),
			200
		);
	}

	// --- Persist ----------------------------------------------------------
	// We track these independently so a partial failure (DB ok, email fails,
	// or vice versa) is logged accurately but still returns 200 — re-running
	// the webhook wouldn't fix a mail-server outage, so retries are pointless.
	$db_ok    = true;
	$email_ok = true;

	if ( $logging_enabled ) {
		$db_ok = citta_stripe_insert_event( $data, $payload );
		if ( ! $db_ok ) {
			citta_stripe_log( 'Database insert failed for payment_intent ' . $data['payment_intent_id'] . ' — continuing so the team is still emailed.' );
		}
	}

	// --- Notify -----------------------------------------------------------
	if ( citta_stripe_option_bool( CITTA_STRIPE_OPT_ENABLE_EMAILS, true ) ) {
		$email_ok = citta_stripe_send_admin_email( $data );
		if ( ! $email_ok ) {
			citta_stripe_log( 'Admin email failed to send for payment_intent ' . $data['payment_intent_id'] . '.' );
		}
	}

	/* =====================================================================
	 * PHASE 2 — iinsight API Integration
	 * ---------------------------------------------------------------------
	 * Create the client case in iinsight. See SECTION 9 for the auth/token
	 * caching and the new_client call itself. The flow:
	 *   1. Authenticate (POST /auth/login, Basic Auth + form-data) — cached.
	 *   2. POST /api1/cases/new_client with the customer + configured IDs.
	 *   3. Update iinsight_case_id + iinsight_status on our log row.
	 *   4. Email the team if creation fails.
	 *
	 * IMPORTANT — idempotency: we only attempt creation when the DB row was
	 * inserted successfully ($db_ok). That row is our duplicate guard, so if a
	 * Stripe retry arrives later it is short-circuited above and we never
	 * create the same case twice. Without a row we skip creation rather than
	 * risk a duplicate case in iinsight.
	 * ===================================================================== */
	if ( $logging_enabled && $db_ok && citta_iinsight_enabled() ) {
		citta_iinsight_create_case_for_event( $data );
	}

	// Fire an action so any future extension can hook in without us having to
	// touch this core handler again. Subscribers receive the fully-extracted,
	// sanitised event data.
	do_action( 'citta_stripe_payment_processed', $data );

	// We always 200 here: the payment genuinely succeeded on Stripe's side, and
	// any partial failure above has already been logged. Asking Stripe to retry
	// wouldn't repair a mail outage or a DB error, and would risk duplicates.
	return new WP_REST_Response(
		array(
			'ok'       => true,
			'db'       => $db_ok,
			'email'    => $email_ok,
		),
		200
	);
}

/**
 * Extract and sanitise the fields we care about from a Checkout Session.
 *
 * Everything returned here has already passed through the appropriate
 * sanitize_*() function, so callers can store it without further cleaning.
 * We never copy raw card data out — only the customer_details Stripe exposes.
 *
 * Why the session (not the payment_intent): the program metadata set on the
 * Payment Link is copied onto the Checkout Session, and the session also
 * carries customer_details and amount_total — everything in one object.
 *
 * @param array  $session    The checkout.session object (data.object).
 * @param string $event_id   Stripe event id.
 * @param string $event_type Event type.
 * @return array{
 *   payment_intent_id:string, event_id:string, event_type:string,
 *   amount:float, currency:string, program_key:string, program_label:string,
 *   customer_name:string, first_name:string, last_name:string,
 *   customer_email:string, customer_phone:string
 * }
 */
function citta_stripe_extract_event_data( $session, $event_id, $event_type ) {
	// amount_total is the final charged amount in the smallest currency unit
	// (cents). Convert to dollars.
	$amount_cents = isset( $session['amount_total'] ) ? (int) $session['amount_total'] : 0;
	$amount       = round( $amount_cents / 100, 2 );

	$currency = isset( $session['currency'] ) ? strtoupper( sanitize_text_field( $session['currency'] ) ) : '';

	// Program identifier — our own metadata on the Payment Link, inherited by
	// the session. This is the whole reason we listen to this event.
	$program_key = '';
	if ( isset( $session['metadata']['program'] ) ) {
		$program_key = sanitize_text_field( $session['metadata']['program'] );
	}

	// Customer contact details live on the session's customer_details. phone is
	// only present if phone-number collection is enabled on the Payment Link.
	$details = isset( $session['customer_details'] ) && is_array( $session['customer_details'] )
		? $session['customer_details']
		: array();

	// Prefer the INDIVIDUAL's name over the business name. When a Payment Link
	// collects both (individual + business name), Stripe sets
	// customer_details.name to the BUSINESS name and puts the actual person in
	// customer_details.individual_name. An NDIS client case is about the person,
	// so we use individual_name when present and fall back to the generic name.
	$full_name = '';
	if ( ! empty( $details['individual_name'] ) ) {
		$full_name = sanitize_text_field( $details['individual_name'] );
	} elseif ( ! empty( $details['name'] ) ) {
		$full_name = sanitize_text_field( $details['name'] );
	}

	$email = isset( $details['email'] ) ? sanitize_email( $details['email'] ) : '';
	$phone = isset( $details['phone'] ) ? sanitize_text_field( $details['phone'] ) : '';

	// Idempotency key: prefer the PaymentIntent id (stable, one per payment).
	// In a session it is an un-expanded string id. Fall back to the session id
	// if for some reason there is no PaymentIntent (e.g. a zero-amount session).
	$payment_intent_id = '';
	if ( ! empty( $session['payment_intent'] ) && is_string( $session['payment_intent'] ) ) {
		$payment_intent_id = $session['payment_intent'];
	} else {
		$payment_intent_id = $session['id'];
	}

	// Best-effort name split: first whitespace token is the first name, the
	// remainder is the last name. This is deliberately simple — we surface the
	// full name everywhere too, so an imperfect split never loses information.
	$first_name = '';
	$last_name  = '';
	if ( '' !== $full_name ) {
		$parts      = preg_split( '/\s+/', $full_name, 2 );
		$first_name = isset( $parts[0] ) ? $parts[0] : '';
		$last_name  = isset( $parts[1] ) ? $parts[1] : '';
	}

	return array(
		'payment_intent_id' => sanitize_text_field( $payment_intent_id ),
		'event_id'          => sanitize_text_field( $event_id ),
		'event_type'        => sanitize_text_field( $event_type ),
		'amount'            => $amount,
		'currency'          => $currency,
		'program_key'       => $program_key,
		'program_label'     => citta_stripe_program_label( $program_key ),
		'customer_name'     => $full_name,
		'first_name'        => $first_name,
		'last_name'         => $last_name,
		'customer_email'    => $email,
		'customer_phone'    => $phone,
	);
}

/**
 * Check whether we have already logged a given payment_intent.
 *
 * @param string $payment_intent_id Stripe payment intent id.
 * @return bool True if a row already exists.
 */
function citta_stripe_event_exists( $payment_intent_id ) {
	global $wpdb;

	$table = citta_stripe_table_name();

	// Prepared statement — never interpolate the id directly. We select COUNT
	// rather than the row because we only need existence.
	$count = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM {$table} WHERE payment_intent_id = %s",
			$payment_intent_id
		)
	);

	return $count > 0;
}

/**
 * Insert a new event row.
 *
 * The UNIQUE index on payment_intent_id is our last line of defence against a
 * race where two webhook deliveries pass the existence check simultaneously;
 * the second INSERT simply fails, which we treat as "already handled".
 *
 * @param array  $data    Extracted event data from citta_stripe_extract_event_data().
 * @param string $payload Raw JSON payload to archive for debugging.
 * @return bool True on success (or benign duplicate), false on real failure.
 */
function citta_stripe_insert_event( $data, $payload ) {
	global $wpdb;

	$table = citta_stripe_table_name();

	// $wpdb->insert() prepares every value internally according to the format
	// array, so this is safe against SQL injection. We store the raw payload
	// verbatim — it never contains full card numbers (Stripe doesn't send them)
	// and is invaluable for debugging.
	$result = $wpdb->insert(
		$table,
		array(
			'payment_intent_id' => $data['payment_intent_id'],
			'event_id'          => $data['event_id'],
			'event_type'        => $data['event_type'],
			'amount'            => $data['amount'],
			'currency'          => $data['currency'],
			'customer_name'     => $data['customer_name'],
			'customer_email'    => $data['customer_email'],
			'customer_phone'    => $data['customer_phone'],
			'program'           => $data['program_key'],
			'raw_payload'       => $payload,
			'iinsight_status'   => 'pending', // Phase 2 will flip this to created/failed.
		),
		array(
			'%s', // payment_intent_id
			'%s', // event_id
			'%s', // event_type
			'%f', // amount
			'%s', // currency
			'%s', // customer_name
			'%s', // customer_email
			'%s', // customer_phone
			'%s', // program
			'%s', // raw_payload
			'%s', // iinsight_status
		)
	);

	// A false result on a UNIQUE collision is the idempotency net catching a
	// race — not a true error — so we don't treat it as fatal upstream.
	return false !== $result;
}

/**
 * Update the iinsight columns on an existing event row.
 *
 * Used by Phase 2 to record the outcome of the case-creation attempt against
 * the row we already logged for this payment.
 *
 * @param string $payment_intent_id Row key.
 * @param string $iinsight_case_id  The iinsight case_number (empty on failure).
 * @param string $status            'created' or 'failed'.
 * @return void
 */
function citta_stripe_update_iinsight_status( $payment_intent_id, $iinsight_case_id, $status ) {
	global $wpdb;

	$wpdb->update(
		citta_stripe_table_name(),
		array(
			'iinsight_case_id' => $iinsight_case_id,
			'iinsight_status'  => $status,
		),
		array( 'payment_intent_id' => $payment_intent_id ),
		array( '%s', '%s' ),
		array( '%s' )
	);
}

/* =============================================================================
 * SECTION 6 — ADMIN NOTIFICATION EMAIL
 * -----------------------------------------------------------------------------
 * A calm, table-based HTML email (table layout is the only reliable way to get
 * consistent rendering across email clients). Tone is deliberately plain and
 * informative — no marketing language — to match CITTA's trauma-informed brand.
 * ============================================================================= */

/**
 * Send the admin notification email for a processed payment.
 *
 * Both the subject and body come from editable templates stored in settings,
 * so the team can change the wording from the WordPress backend without
 * touching code. Merge tags such as {amount} are replaced here.
 *
 * @param array $data Extracted event data.
 * @return bool Whatever wp_mail() returns (true if accepted for delivery).
 */
function citta_stripe_send_admin_email( $data ) {
	$to = get_option( CITTA_STRIPE_OPT_ADMIN_EMAIL, CITTA_STRIPE_DEFAULT_ADMIN_EMAIL );

	if ( empty( $to ) || ! is_email( $to ) ) {
		citta_stripe_log( 'Admin email not sent: notification address is missing or invalid.' );
		return false;
	}

	// Build the {tag} => value map once; reused for subject and body.
	$replacements = citta_stripe_email_merge_values( $data );

	$subject_template = get_option( CITTA_STRIPE_OPT_EMAIL_SUBJECT, citta_stripe_default_email_subject() );
	$body_template    = get_option( CITTA_STRIPE_OPT_EMAIL_BODY, citta_stripe_default_email_body() );

	// Subject is plain text: strip any HTML that a merge value might smuggle in.
	$subject = wp_strip_all_tags( citta_stripe_apply_merge_tags( $subject_template, $replacements, false ) );

	// Body is HTML: merge values are HTML-escaped during substitution so
	// customer data can never inject markup, but the template's own HTML stays.
	$body = citta_stripe_apply_merge_tags( $body_template, $replacements, true );

	// HTML email needs the right Content-Type header.
	$headers = array( 'Content-Type: text/html; charset=UTF-8' );

	return wp_mail( $to, $subject, $body, $headers );
}

/**
 * Build the merge-tag => raw-value map for a payment.
 *
 * Values are RAW here (not escaped); escaping happens in
 * citta_stripe_apply_merge_tags() so the same map serves both the plain-text
 * subject and the HTML body correctly.
 *
 * @param array $data Extracted event data.
 * @return array<string,string> Map of "{tag}" => value.
 */
function citta_stripe_email_merge_values( $data ) {
	$amount_display = citta_stripe_format_amount( $data['amount'], $data['currency'] );
	$timestamp      = wp_date( 'l, j F Y \a\t g:i a', time() );

	// Empty fields render as an em dash so emails never show blank gaps.
	$dash = static function ( $v ) {
		return ( is_string( $v ) && '' !== $v ) ? $v : '—';
	};

	return array(
		'{program}'        => $data['program_label'],
		'{amount}'         => $amount_display,
		'{name}'           => $dash( $data['customer_name'] ),
		'{first_name}'     => $dash( $data['first_name'] ),
		'{last_name}'      => $dash( $data['last_name'] ),
		'{email}'          => $dash( $data['customer_email'] ),
		'{phone}'          => $dash( $data['customer_phone'] ),
		'{currency}'       => $dash( $data['currency'] ),
		'{payment_intent}' => $data['payment_intent_id'],
		'{timestamp}'      => $timestamp,
	);
}

/**
 * Replace merge tags in a template.
 *
 * @param string               $template     Template text containing {tags}.
 * @param array<string,string> $replacements Map of "{tag}" => raw value.
 * @param bool                 $escape_html  When true, values are run through
 *                                           esc_html() before substitution
 *                                           (use for HTML bodies).
 * @return string Template with all tags replaced.
 */
function citta_stripe_apply_merge_tags( $template, $replacements, $escape_html ) {
	$search  = array();
	$replace = array();

	foreach ( $replacements as $tag => $value ) {
		$search[]  = $tag;
		$replace[] = $escape_html ? esc_html( $value ) : $value;
	}

	return str_replace( $search, $replace, $template );
}

/**
 * Format a monetary amount for human display, e.g. "AUD $2,327.88".
 *
 * @param float  $amount   Amount in dollars.
 * @param string $currency Currency code (e.g. "AUD").
 * @return string Formatted amount.
 */
function citta_stripe_format_amount( $amount, $currency ) {
	$currency = $currency !== '' ? $currency : 'AUD';
	return sprintf( '%s $%s', $currency, number_format( (float) $amount, 2 ) );
}

/**
 * The default email subject template (used until an admin customises it).
 *
 * @return string
 */
function citta_stripe_default_email_subject() {
	return 'New Stripe Payment — {program} — {amount}';
}

/**
 * The default HTML email body template (used until an admin customises it).
 *
 * Uses inline styles + a layout table because email clients strip <style>
 * blocks and ignore most modern CSS. {Merge tags} are filled in at send time;
 * their values are HTML-escaped, so the only HTML here is our own trusted
 * template. Palette is the calm, muted CITTA brand.
 *
 * @return string HTML template.
 */
function citta_stripe_default_email_body() {
	return '<div style="background:#f6f4f0;padding:24px 0;font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;">
	<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="max-width:560px;margin:0 auto;background:#ffffff;border-radius:10px;overflow:hidden;border:1px solid #ece8e1;">
		<tr>
			<td style="background:#3d4a42;padding:24px 28px;">
				<div style="color:#ffffff;font-size:18px;font-weight:600;letter-spacing:0.2px;">CITTA</div>
				<div style="color:#cdd6cf;font-size:13px;margin-top:4px;">New payment received</div>
			</td>
		</tr>
		<tr>
			<td style="padding:24px 28px 8px;">
				<p style="margin:0 0 18px;color:#4a443d;font-size:15px;line-height:1.5;">
					A payment has been received through Stripe. The details are below for your records.
				</p>
				<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="border:1px solid #ece8e1;border-radius:8px;border-collapse:separate;overflow:hidden;">
					<tr>
						<td style="padding:10px 16px;border-bottom:1px solid #ece8e1;color:#6b6258;font-size:14px;width:40%;vertical-align:top;">Program</td>
						<td style="padding:10px 16px;border-bottom:1px solid #ece8e1;color:#2f2a25;font-size:14px;font-weight:600;">{program}</td>
					</tr>
					<tr>
						<td style="padding:10px 16px;border-bottom:1px solid #ece8e1;color:#6b6258;font-size:14px;vertical-align:top;">Amount</td>
						<td style="padding:10px 16px;border-bottom:1px solid #ece8e1;color:#2f2a25;font-size:14px;font-weight:600;">{amount}</td>
					</tr>
					<tr>
						<td style="padding:10px 16px;border-bottom:1px solid #ece8e1;color:#6b6258;font-size:14px;vertical-align:top;">Name</td>
						<td style="padding:10px 16px;border-bottom:1px solid #ece8e1;color:#2f2a25;font-size:14px;font-weight:600;">{name}</td>
					</tr>
					<tr>
						<td style="padding:10px 16px;border-bottom:1px solid #ece8e1;color:#6b6258;font-size:14px;vertical-align:top;">Email</td>
						<td style="padding:10px 16px;border-bottom:1px solid #ece8e1;color:#2f2a25;font-size:14px;font-weight:600;">{email}</td>
					</tr>
					<tr>
						<td style="padding:10px 16px;border-bottom:1px solid #ece8e1;color:#6b6258;font-size:14px;vertical-align:top;">Phone</td>
						<td style="padding:10px 16px;border-bottom:1px solid #ece8e1;color:#2f2a25;font-size:14px;font-weight:600;">{phone}</td>
					</tr>
					<tr>
						<td style="padding:10px 16px;border-bottom:1px solid #ece8e1;color:#6b6258;font-size:14px;vertical-align:top;">Payment Intent</td>
						<td style="padding:10px 16px;border-bottom:1px solid #ece8e1;color:#2f2a25;font-size:14px;font-weight:600;">{payment_intent}</td>
					</tr>
					<tr>
						<td style="padding:10px 16px;color:#6b6258;font-size:14px;vertical-align:top;">Received</td>
						<td style="padding:10px 16px;color:#2f2a25;font-size:14px;font-weight:600;">{timestamp}</td>
					</tr>
				</table>
			</td>
		</tr>
		<tr>
			<td style="padding:8px 28px 26px;">
				<p style="margin:14px 0 0;color:#8a8278;font-size:12px;line-height:1.5;">
					This is an automated notification from the CITTA Stripe bridge.
					No action is required unless you are following up with this client.
				</p>
			</td>
		</tr>
	</table>
</div>';
}

/* =============================================================================
 * SECTION 7 — ADMIN: SETTINGS PAGE
 * -----------------------------------------------------------------------------
 * Implemented with the WordPress Settings API so saving, nonces, and
 * capability checks are handled by core. Two menu entries are registered: the
 * main settings page and the event log submenu.
 * ============================================================================= */

add_action( 'admin_menu', 'citta_stripe_register_admin_pages' );
add_action( 'admin_init', 'citta_stripe_register_settings' );

/**
 * Register the Settings page and the Event Log submenu.
 *
 * @return void
 */
function citta_stripe_register_admin_pages() {
	// Main page under the Settings menu.
	add_options_page(
		'CITTA Stripe', // Page <title>.
		'CITTA Stripe', // Menu label.
		'manage_options', // Only administrators.
		CITTA_STRIPE_SETTINGS_PAGE,
		'citta_stripe_render_settings_page'
	);

	// Event Log as a submenu sitting under the same Settings page. Using the
	// settings page slug as the parent groups them together in the menu.
	add_submenu_page(
		'options-general.php',
		'CITTA Stripe — Event Log',
		'CITTA Stripe Log',
		'manage_options',
		CITTA_STRIPE_LOG_PAGE,
		'citta_stripe_render_log_page'
	);
}

/**
 * Register settings, sections, and fields with the Settings API.
 *
 * Each register_setting() call wires a dedicated sanitize callback so input is
 * cleaned before it is ever stored.
 *
 * @return void
 */
function citta_stripe_register_settings() {
	register_setting(
		CITTA_STRIPE_SETTINGS_GROUP,
		CITTA_STRIPE_OPT_SIGNING_SECRET,
		array(
			'type'              => 'string',
			'sanitize_callback' => 'citta_stripe_sanitize_signing_secret',
			'default'           => '',
		)
	);

	register_setting(
		CITTA_STRIPE_SETTINGS_GROUP,
		CITTA_STRIPE_OPT_ADMIN_EMAIL,
		array(
			'type'              => 'string',
			'sanitize_callback' => 'citta_stripe_sanitize_email_option',
			'default'           => CITTA_STRIPE_DEFAULT_ADMIN_EMAIL,
		)
	);

	register_setting(
		CITTA_STRIPE_SETTINGS_GROUP,
		CITTA_STRIPE_OPT_ENABLE_LOGGING,
		array(
			'type'              => 'string',
			'sanitize_callback' => 'citta_stripe_sanitize_checkbox',
			'default'           => '1',
		)
	);

	register_setting(
		CITTA_STRIPE_SETTINGS_GROUP,
		CITTA_STRIPE_OPT_ENABLE_EMAILS,
		array(
			'type'              => 'string',
			'sanitize_callback' => 'citta_stripe_sanitize_checkbox',
			'default'           => '1',
		)
	);

	register_setting(
		CITTA_STRIPE_SETTINGS_GROUP,
		CITTA_STRIPE_OPT_EMAIL_SUBJECT,
		array(
			'type'              => 'string',
			'sanitize_callback' => 'citta_stripe_sanitize_email_subject',
			'default'           => citta_stripe_default_email_subject(),
		)
	);

	register_setting(
		CITTA_STRIPE_SETTINGS_GROUP,
		CITTA_STRIPE_OPT_EMAIL_BODY,
		array(
			'type'              => 'string',
			'sanitize_callback' => 'citta_stripe_sanitize_email_body',
			'default'           => citta_stripe_default_email_body(),
		)
	);

	register_setting(
		CITTA_STRIPE_SETTINGS_GROUP,
		CITTA_STRIPE_OPT_DELETE_ON_UNINSTALL,
		array(
			'type'              => 'string',
			'sanitize_callback' => 'citta_stripe_sanitize_checkbox',
			'default'           => '',
		)
	);

	// One section holds all fields; the render callbacks below draw each input.
	add_settings_section(
		'citta_stripe_main_section',
		'Webhook & Notification Settings',
		'citta_stripe_settings_section_intro',
		CITTA_STRIPE_SETTINGS_PAGE
	);

	add_settings_field(
		CITTA_STRIPE_OPT_SIGNING_SECRET,
		'Stripe Signing Secret',
		'citta_stripe_field_signing_secret',
		CITTA_STRIPE_SETTINGS_PAGE,
		'citta_stripe_main_section'
	);

	add_settings_field(
		CITTA_STRIPE_OPT_ADMIN_EMAIL,
		'Notification Email',
		'citta_stripe_field_admin_email',
		CITTA_STRIPE_SETTINGS_PAGE,
		'citta_stripe_main_section'
	);

	add_settings_field(
		CITTA_STRIPE_OPT_ENABLE_LOGGING,
		'Logging',
		'citta_stripe_field_enable_logging',
		CITTA_STRIPE_SETTINGS_PAGE,
		'citta_stripe_main_section'
	);

	add_settings_field(
		CITTA_STRIPE_OPT_ENABLE_EMAILS,
		'Admin Emails',
		'citta_stripe_field_enable_emails',
		CITTA_STRIPE_SETTINGS_PAGE,
		'citta_stripe_main_section'
	);

	add_settings_field(
		CITTA_STRIPE_OPT_EMAIL_SUBJECT,
		'Email Subject',
		'citta_stripe_field_email_subject',
		CITTA_STRIPE_SETTINGS_PAGE,
		'citta_stripe_main_section'
	);

	add_settings_field(
		CITTA_STRIPE_OPT_EMAIL_BODY,
		'Email Body',
		'citta_stripe_field_email_body',
		CITTA_STRIPE_SETTINGS_PAGE,
		'citta_stripe_main_section'
	);

	add_settings_field(
		CITTA_STRIPE_OPT_DELETE_ON_UNINSTALL,
		'Delete Data on Uninstall',
		'citta_stripe_field_delete_on_uninstall',
		CITTA_STRIPE_SETTINGS_PAGE,
		'citta_stripe_main_section'
	);
}

/* ---- Sanitisers ---------------------------------------------------------- */

/**
 * Sanitise the Stripe signing secret.
 *
 * WHY a bespoke sanitiser: the secret is sensitive and shaped (whsec_...). We
 * trim and strip tags but never log it. If the field is submitted empty we
 * preserve the existing stored value so an accidental blank save doesn't wipe
 * a working secret.
 *
 * @param string $value Raw submitted value.
 * @return string Cleaned secret.
 */
function citta_stripe_sanitize_signing_secret( $value ) {
	$value = is_string( $value ) ? trim( wp_strip_all_tags( $value ) ) : '';

	if ( '' === $value ) {
		// Keep whatever was there before rather than clobbering it with blank.
		return (string) get_option( CITTA_STRIPE_OPT_SIGNING_SECRET, '' );
	}

	return $value;
}

/**
 * Sanitise the notification email option, falling back to the default.
 *
 * @param string $value Raw submitted value.
 * @return string Valid email or the configured default.
 */
function citta_stripe_sanitize_email_option( $value ) {
	$email = sanitize_email( (string) $value );

	if ( empty( $email ) || ! is_email( $email ) ) {
		add_settings_error(
			CITTA_STRIPE_OPT_ADMIN_EMAIL,
			'invalid_email',
			'The notification email was invalid, so the previous address was kept.',
			'error'
		);
		return (string) get_option( CITTA_STRIPE_OPT_ADMIN_EMAIL, CITTA_STRIPE_DEFAULT_ADMIN_EMAIL );
	}

	return $email;
}

/**
 * Normalise a checkbox to "1" or "".
 *
 * @param mixed $value Raw submitted value.
 * @return string "1" when checked, "" otherwise.
 */
function citta_stripe_sanitize_checkbox( $value ) {
	return ! empty( $value ) ? '1' : '';
}

/**
 * Sanitise the email subject template.
 *
 * Subjects are plain text (no HTML) and may contain merge tags like {amount}.
 * An empty submission resets to the built-in default so the team can never end
 * up with a blank subject line.
 *
 * @param string $value Raw submitted value.
 * @return string Cleaned subject template.
 */
function citta_stripe_sanitize_email_subject( $value ) {
	$value = is_string( $value ) ? sanitize_text_field( $value ) : '';
	return '' !== $value ? $value : citta_stripe_default_email_subject();
}

/**
 * Sanitise the email body template.
 *
 * The body is HTML written by an administrator, so we run it through
 * wp_kses_post() — that strips scripts/iframes and other dangerous markup while
 * keeping the table/inline-style markup email clients need. Customer data is
 * escaped separately at merge time, so the only HTML here is the admin's own
 * template. An empty submission resets to the default template.
 *
 * @param string $value Raw submitted value.
 * @return string Cleaned body template.
 */
function citta_stripe_sanitize_email_body( $value ) {
	if ( ! is_string( $value ) || '' === trim( $value ) ) {
		return citta_stripe_default_email_body();
	}
	// wp_unslash() first because WP slashes superglobals; then kses for safety.
	return wp_kses_post( wp_unslash( $value ) );
}

/* ---- Field + section renderers ------------------------------------------ */

/**
 * Intro text for the settings section.
 *
 * @return void
 */
function citta_stripe_settings_section_intro() {
	echo '<p style="max-width:640px;color:#50555a;">Configure how the bridge verifies Stripe webhooks and notifies your team. Copy the webhook URL below into your Stripe dashboard endpoint.</p>';
}

/**
 * Render the signing-secret password field.
 *
 * @return void
 */
function citta_stripe_field_signing_secret() {
	$has_secret = ! empty( get_option( CITTA_STRIPE_OPT_SIGNING_SECRET, '' ) );
	?>
	<input
		type="password"
		name="<?php echo esc_attr( CITTA_STRIPE_OPT_SIGNING_SECRET ); ?>"
		value=""
		autocomplete="new-password"
		placeholder="<?php echo $has_secret ? 'Stored — leave blank to keep current' : 'whsec_...'; ?>"
		class="regular-text"
	/>
	<p class="description">
		<?php
		// We never echo the stored secret back to the page — only whether one
		// exists. Leaving the field blank keeps the current value.
		echo $has_secret
			? 'A signing secret is currently saved. Enter a new value only to replace it.'
			: 'Paste the endpoint signing secret from Stripe (starts with <code>whsec_</code>).';
		?>
	</p>
	<?php
}

/**
 * Render the notification email field.
 *
 * @return void
 */
function citta_stripe_field_admin_email() {
	$value = get_option( CITTA_STRIPE_OPT_ADMIN_EMAIL, CITTA_STRIPE_DEFAULT_ADMIN_EMAIL );
	?>
	<input
		type="email"
		name="<?php echo esc_attr( CITTA_STRIPE_OPT_ADMIN_EMAIL ); ?>"
		value="<?php echo esc_attr( $value ); ?>"
		class="regular-text"
	/>
	<p class="description">Where payment notifications are sent. Required for emails to be delivered — if left blank, notifications are skipped.</p>
	<?php
}

/**
 * Render the "enable logging" checkbox.
 *
 * @return void
 */
function citta_stripe_field_enable_logging() {
	$checked = citta_stripe_option_bool( CITTA_STRIPE_OPT_ENABLE_LOGGING, true );
	?>
	<label>
		<input type="checkbox" name="<?php echo esc_attr( CITTA_STRIPE_OPT_ENABLE_LOGGING ); ?>" value="1" <?php checked( $checked ); ?> />
		Record each payment in the event log (recommended — also powers idempotency).
	</label>
	<?php
}

/**
 * Render the "enable admin emails" checkbox.
 *
 * @return void
 */
function citta_stripe_field_enable_emails() {
	$checked = citta_stripe_option_bool( CITTA_STRIPE_OPT_ENABLE_EMAILS, true );
	?>
	<label>
		<input type="checkbox" name="<?php echo esc_attr( CITTA_STRIPE_OPT_ENABLE_EMAILS ); ?>" value="1" <?php checked( $checked ); ?> />
		Email the notification address when a payment is received.
	</label>
	<?php
}

/**
 * Render a small reference list of the merge tags available in templates.
 *
 * WHY: editors need to know which {tokens} they can use; showing them inline
 * next to the fields beats hiding it in documentation.
 *
 * @return void
 */
function citta_stripe_render_merge_tag_help() {
	$tags = array(
		'{program}'        => 'Program name (e.g. Citta Foundation Program)',
		'{amount}'         => 'Amount with currency (e.g. AUD $2,327.88)',
		'{name}'           => 'Customer full name',
		'{first_name}'     => 'Customer first name',
		'{last_name}'      => 'Customer last name',
		'{email}'          => 'Customer email',
		'{phone}'          => 'Customer phone',
		'{currency}'       => 'Currency code (e.g. AUD)',
		'{payment_intent}' => 'Stripe payment intent ID',
		'{timestamp}'      => 'Date/time the payment was received',
	);
	echo '<p class="description" style="margin-top:6px;">Available merge tags:</p>';
	echo '<ul style="margin:4px 0 0;columns:2;max-width:640px;font-size:12px;color:#50555a;">';
	foreach ( $tags as $tag => $desc ) {
		printf(
			'<li><code>%s</code> — %s</li>',
			esc_html( $tag ),
			esc_html( $desc )
		);
	}
	echo '</ul>';
}

/**
 * Render the email subject template field.
 *
 * @return void
 */
function citta_stripe_field_email_subject() {
	$value = get_option( CITTA_STRIPE_OPT_EMAIL_SUBJECT, citta_stripe_default_email_subject() );
	?>
	<input
		type="text"
		name="<?php echo esc_attr( CITTA_STRIPE_OPT_EMAIL_SUBJECT ); ?>"
		value="<?php echo esc_attr( $value ); ?>"
		class="large-text"
	/>
	<p class="description">Subject line for the notification email. Merge tags below are supported. Leave blank to restore the default.</p>
	<?php
}

/**
 * Render the email body template field (HTML textarea).
 *
 * We use a plain <textarea> rather than the rich editor on purpose: the rich
 * editor (TinyMCE) rewrites table/inline-style markup that email clients rely
 * on. Editors paste/adjust HTML directly here.
 *
 * @return void
 */
function citta_stripe_field_email_body() {
	$value = get_option( CITTA_STRIPE_OPT_EMAIL_BODY, citta_stripe_default_email_body() );
	?>
	<textarea
		name="<?php echo esc_attr( CITTA_STRIPE_OPT_EMAIL_BODY ); ?>"
		rows="18"
		class="large-text code"
		style="font-family:monospace;font-size:12px;"
	><?php echo esc_textarea( $value ); ?></textarea>
	<p class="description">HTML body of the notification email. Merge tags are replaced with the payment details. Leave blank to restore the default template.</p>
	<?php
	citta_stripe_render_merge_tag_help();
}

/**
 * Render the "delete data on uninstall" checkbox.
 *
 * @return void
 */
function citta_stripe_field_delete_on_uninstall() {
	$checked = citta_stripe_option_bool( CITTA_STRIPE_OPT_DELETE_ON_UNINSTALL, false );
	?>
	<label>
		<input type="checkbox" name="<?php echo esc_attr( CITTA_STRIPE_OPT_DELETE_ON_UNINSTALL ); ?>" value="1" <?php checked( $checked ); ?> />
		When the plugin is deleted, also drop the events table and remove all settings.
	</label>
	<p class="description">Off by default. Leave unchecked to preserve your payment history if the plugin is ever removed and reinstalled.</p>
	<?php
}

/**
 * Render the full settings page, including the copyable webhook URL.
 *
 * @return void
 */
function citta_stripe_render_settings_page() {
	// Capability gate — belt and braces alongside the menu capability.
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to access this page.', 'citta-stripe-iinsight' ) );
	}

	$webhook_url = citta_stripe_webhook_url();
	?>
	<div class="wrap">
		<h1>CITTA Stripe to iinsight Bridge</h1>

		<?php // Surface any sanitiser validation messages. ?>
		<?php settings_errors(); ?>

		<div style="background:#fff;border:1px solid #dcd7ce;border-left:4px solid #3d4a42;padding:14px 18px;margin:16px 0;max-width:760px;">
			<strong>Your webhook endpoint URL</strong>
			<p style="margin:8px 0;">Add this as a webhook endpoint in your Stripe dashboard and send the <code>checkout.session.completed</code> event:</p>
			<input
				type="text"
				readonly
				onfocus="this.select();"
				value="<?php echo esc_attr( $webhook_url ); ?>"
				class="large-text code"
				style="background:#f6f4f0;"
			/>
		</div>

		<form method="post" action="options.php">
			<?php
			// settings_fields() outputs the nonce, action, and option_page
			// hidden fields the Settings API needs — this is our nonce.
			settings_fields( CITTA_STRIPE_SETTINGS_GROUP );
			do_settings_sections( CITTA_STRIPE_SETTINGS_PAGE );
			submit_button( 'Save Settings' );
			?>
		</form>

		<p style="max-width:760px;color:#8a8278;font-size:12px;">
			Phase 2 (automatic iinsight case creation) is available in the section below. When enabled, each successful payment creates a client case in iinsight, and the result appears in the Event Log&rsquo;s iinsight Status column. Test in the UAT sandbox first.
		</p>
	</div>
	<?php
}

/* =============================================================================
 * SECTION 8 — ADMIN: EVENT LOG PAGE
 * -----------------------------------------------------------------------------
 * A simple, escaped HTML table of the most recent 50 events, newest first,
 * with a collapsible raw-payload section per row for debugging.
 * ============================================================================= */

/**
 * Render the event log page.
 *
 * @return void
 */
function citta_stripe_render_log_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to access this page.', 'citta-stripe-iinsight' ) );
	}

	global $wpdb;
	$table = citta_stripe_table_name();

	// Most recent 50, newest first. No user input feeds this query, but we
	// still use a constant LIMIT and a fixed ORDER BY to keep it predictable.
	$rows = $wpdb->get_results(
		"SELECT * FROM {$table} ORDER BY created_at DESC, id DESC LIMIT 50",
		ARRAY_A
	);
	?>
	<div class="wrap">
		<h1>CITTA Stripe — Event Log</h1>
		<p style="color:#50555a;">The 50 most recent payment events, newest first.</p>

		<?php if ( empty( $rows ) ) : ?>
			<div style="background:#fff;border:1px solid #dcd7ce;padding:18px;max-width:600px;">
				No events have been recorded yet. Once a customer completes a payment, it will appear here.
			</div>
		<?php else : ?>
			<table class="widefat striped" style="margin-top:12px;">
				<thead>
					<tr>
						<th>Date / Time</th>
						<th>Payment Intent</th>
						<th>Customer</th>
						<th>Email</th>
						<th>Program</th>
						<th>Amount</th>
						<th>iinsight Status</th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $rows as $row ) : ?>
						<?php
						// Format helpers — every value below is escaped on output.
						$created  = ! empty( $row['created_at'] ) ? mysql2date( 'j M Y, g:i a', $row['created_at'] ) : '—';
						$program  = citta_stripe_program_label( isset( $row['program'] ) ? $row['program'] : '' );
						$amount   = citta_stripe_format_amount(
							isset( $row['amount'] ) ? $row['amount'] : 0,
							isset( $row['currency'] ) ? $row['currency'] : 'AUD'
						);
						$status   = isset( $row['iinsight_status'] ) ? $row['iinsight_status'] : 'pending';
						$raw      = isset( $row['raw_payload'] ) ? $row['raw_payload'] : '';
						// Pretty-print the stored JSON for the debug view.
						$decoded  = json_decode( $raw, true );
						$pretty   = ( JSON_ERROR_NONE === json_last_error() && null !== $decoded )
							? wp_json_encode( $decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES )
							: $raw;
						?>
						<tr>
							<td><?php echo esc_html( $created ); ?></td>
							<td><code><?php echo esc_html( $row['payment_intent_id'] ); ?></code></td>
							<td><?php echo esc_html( $row['customer_name'] !== '' ? $row['customer_name'] : '—' ); ?></td>
							<td><?php echo esc_html( $row['customer_email'] !== '' ? $row['customer_email'] : '—' ); ?></td>
							<td><?php echo esc_html( $program ); ?></td>
							<td><?php echo esc_html( $amount ); ?></td>
							<td><?php echo esc_html( ucfirst( $status ) ); ?></td>
						</tr>
						<tr>
							<td colspan="7" style="background:#fbfaf8;">
								<details>
									<summary style="cursor:pointer;color:#3d4a42;">View raw payload</summary>
									<pre style="white-space:pre-wrap;word-break:break-word;max-height:320px;overflow:auto;background:#2f2a25;color:#e9e4db;padding:14px;border-radius:6px;margin-top:8px;font-size:12px;"><?php echo esc_html( $pretty ); ?></pre>
								</details>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</div>
	<?php
}

/* =============================================================================
 * SECTION 9 — PHASE 2: iinsight INTEGRATION
 * -----------------------------------------------------------------------------
 * Authenticate to iinsight, cache the token, and create the client case when a
 * payment is processed. All iinsight settings live in ONE array option
 * (CITTA_STRIPE_OPT_IIN) so there are no surprises at uninstall time.
 *
 * Reference (confirmed from the iinsight Developer Portal):
 *   - POST {base}/auth/login           Basic Auth (Client ID/secret) + form-data
 *                                       grant_type=password, username, password
 *                                       -> { access_token, expires_in, ... }
 *   - POST {base}/api1/cases/new_client Bearer token + the fields below.
 * ============================================================================= */

/**
 * Return the iinsight settings array, merged over safe defaults.
 *
 * @return array<string,string>
 */
function citta_iinsight_settings() {
	$defaults = array(
		'enable'               => '',
		'env'                  => 'uat', // Default to the safe UAT sandbox.
		'client_id'            => '',
		'client_secret'        => '',
		'username'             => '',
		'password'             => '',
		'business_division_id' => '',
		'service_contract_id'  => '',
		'finance_template_id'  => '',
		'team_id'              => '',
		'assigned_to'          => '',
	);

	$saved = get_option( CITTA_STRIPE_OPT_IIN, array() );
	if ( ! is_array( $saved ) ) {
		$saved = array();
	}

	return array_merge( $defaults, $saved );
}

/**
 * Is the iinsight integration switched on?
 *
 * @return bool
 */
function citta_iinsight_enabled() {
	$s = citta_iinsight_settings();
	return ! empty( $s['enable'] );
}

/**
 * Base URL for the configured environment.
 *
 * @return string
 */
function citta_iinsight_base_url() {
	$s = citta_iinsight_settings();
	return ( 'production' === $s['env'] ) ? CITTA_STRIPE_IIN_URL_PROD : CITTA_STRIPE_IIN_URL_UAT;
}

/**
 * Obtain an iinsight access token, using a cached one when available.
 *
 * The token is cached in a transient for (expires_in - 60s) so we authenticate
 * at most once per hour rather than on every webhook. We NEVER log the
 * credentials or the token itself.
 *
 * @param bool $force Force a fresh login, ignoring any cached token.
 * @return string|WP_Error Access token on success, WP_Error on failure.
 */
function citta_iinsight_get_token( $force = false ) {
	if ( ! $force ) {
		$cached = get_transient( CITTA_STRIPE_IIN_TOKEN_TRANSIENT );
		if ( ! empty( $cached ) ) {
			return $cached;
		}
	}

	$s = citta_iinsight_settings();

	if ( empty( $s['client_id'] ) || empty( $s['client_secret'] ) || empty( $s['username'] ) || empty( $s['password'] ) ) {
		return new WP_Error( 'citta_iinsight_no_creds', 'iinsight credentials are not fully configured.' );
	}

	// Basic Auth header carries the Client ID / Client secret pair. The
	// grant_type=password form body carries the iinsight user login.
	$response = wp_remote_post(
		citta_iinsight_base_url() . '/auth/login',
		array(
			'timeout' => 20,
			'headers' => array(
				'Authorization' => 'Basic ' . base64_encode( $s['client_id'] . ':' . $s['client_secret'] ),
			),
			'body'    => array(
				'grant_type' => 'password',
				'username'   => $s['username'],
				'password'   => $s['password'],
			),
		)
	);

	if ( is_wp_error( $response ) ) {
		citta_stripe_log( 'iinsight login transport error: ' . $response->get_error_message() );
		return $response;
	}

	$code = wp_remote_retrieve_response_code( $response );
	$body = json_decode( wp_remote_retrieve_body( $response ), true );

	if ( 200 !== (int) $code || empty( $body['access_token'] ) ) {
		// Log the status code but never the body (it may echo credentials).
		citta_stripe_log( 'iinsight login failed with HTTP ' . $code . '.' );
		return new WP_Error( 'citta_iinsight_login_failed', 'iinsight login failed (HTTP ' . $code . ').' );
	}

	$token   = $body['access_token'];
	$expires = isset( $body['expires_in'] ) ? (int) $body['expires_in'] : 3600;

	// Keep a 60s safety margin so we never use a token in its final second.
	set_transient( CITTA_STRIPE_IIN_TOKEN_TRANSIENT, $token, max( 60, $expires - 60 ) );

	return $token;
}

/**
 * High-level helper: create the iinsight case for a processed event and record
 * the outcome on our log row. Emails the team on failure.
 *
 * This wraps the raw API call so the webhook handler stays readable. It never
 * throws — any problem is logged and surfaced via the iinsight_status column.
 *
 * @param array $data Extracted event data.
 * @return void
 */
function citta_iinsight_create_case_for_event( $data ) {
	$result = citta_iinsight_create_case( $data );

	if ( is_wp_error( $result ) ) {
		citta_stripe_update_iinsight_status( $data['payment_intent_id'], '', 'failed' );
		citta_stripe_log( 'iinsight case creation failed for ' . $data['payment_intent_id'] . ': ' . $result->get_error_message() );
		citta_iinsight_send_failure_email( $data, $result->get_error_message() );
		return;
	}

	citta_stripe_update_iinsight_status( $data['payment_intent_id'], (string) $result['case_id'], 'created' );
	citta_stripe_log( 'iinsight case created for ' . $data['payment_intent_id'] . ' (case ' . $result['case_id'] . ').' );
}

/**
 * Create a new client (Person) case in iinsight.
 *
 * Maps our Stripe customer data plus the configured division/contract/template/
 * team/assignee IDs onto the new_client form fields. Retries once with a fresh
 * token if the first attempt is rejected as unauthorised (expired token).
 *
 * @param array $data Extracted event data.
 * @return array{case_id:string,case_n:string}|WP_Error
 */
function citta_iinsight_create_case( $data ) {
	$s = citta_iinsight_settings();

	// These IDs are mandatory for new_client and can only come from CITTA's
	// iinsight configuration. Fail clearly (and early) if any are missing.
	$required = array( 'business_division_id', 'service_contract_id', 'finance_template_id', 'team_id', 'assigned_to' );
	foreach ( $required as $key ) {
		if ( '' === trim( (string) $s[ $key ] ) ) {
			return new WP_Error( 'citta_iinsight_config', 'iinsight setting "' . $key . '" is not configured.' );
		}
	}

	// iinsight requires both names for a Person case. Stripe may only give one
	// word, so fall back to a placeholder rather than have the API reject us.
	$first_name = '' !== $data['first_name'] ? $data['first_name'] : $data['customer_name'];
	$last_name  = '' !== $data['last_name'] ? $data['last_name'] : '-';

	$amount_display = citta_stripe_format_amount( $data['amount'], $data['currency'] );

	$fields = array(
		'case_type'            => 1, // 1 = Person.
		'business_division_id' => $s['business_division_id'],
		'service_contract_id'  => $s['service_contract_id'],
		'finance_template_id'  => $s['finance_template_id'],
		'case_status'          => 'Paid – Awaiting Booking',
		'team_id'              => $s['team_id'],
		'assigned_to'          => $s['assigned_to'],
		'first_name'           => $first_name,
		'last_name'            => $last_name,
		'email'                => $data['customer_email'],
		'mobile'               => $data['customer_phone'],
		'reason_for_referral'  => $data['program_label'],
		// Traceability: tie the iinsight case back to the exact Stripe payment.
		'comments'             => sprintf(
			'Created automatically from a Stripe payment. Program: %s. Amount: %s. Payment Intent: %s.',
			$data['program_label'],
			$amount_display,
			$data['payment_intent_id']
		),
	);

	$result = citta_iinsight_post_new_client( $fields );

	// A 401 means the cached token expired between calls — refresh once.
	if ( is_wp_error( $result ) && 'citta_iinsight_unauthorized' === $result->get_error_code() ) {
		$token = citta_iinsight_get_token( true );
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$result = citta_iinsight_post_new_client( $fields );
	}

	return $result;
}

/**
 * Low-level POST to /api1/cases/new_client with a Bearer token.
 *
 * @param array $fields Form fields to send.
 * @return array{case_id:string,case_n:string}|WP_Error
 */
function citta_iinsight_post_new_client( $fields ) {
	$token = citta_iinsight_get_token();
	if ( is_wp_error( $token ) ) {
		return $token;
	}

	$response = wp_remote_post(
		citta_iinsight_base_url() . '/api1/cases/new_client',
		array(
			'timeout' => 30,
			'headers' => array(
				'Authorization' => 'Bearer ' . $token,
			),
			'body'    => $fields,
		)
	);

	if ( is_wp_error( $response ) ) {
		return $response;
	}

	$code = (int) wp_remote_retrieve_response_code( $response );
	$body = json_decode( wp_remote_retrieve_body( $response ), true );

	if ( 401 === $code ) {
		return new WP_Error( 'citta_iinsight_unauthorized', 'iinsight rejected the token (HTTP 401).' );
	}

	// Success is signalled by a case_number in the response.
	if ( ( 200 === $code || 201 === $code ) && is_array( $body ) && ! empty( $body['case_number'] ) ) {
		return array(
			'case_id' => (string) $body['case_number'],
			'case_n'  => isset( $body['case_n'] ) ? (string) $body['case_n'] : '',
		);
	}

	// Anything else is a failure. Capture iinsight's message if it sent one.
	$message = is_array( $body ) && ! empty( $body['response'] ) ? $body['response'] : 'Unexpected response';
	return new WP_Error( 'citta_iinsight_create_failed', 'iinsight new_client failed (HTTP ' . $code . '): ' . $message );
}

/**
 * Email the team when an iinsight case could not be created, so a human can
 * create it manually. Plain, calm text in keeping with CITTA's tone.
 *
 * @param array  $data    Extracted event data.
 * @param string $message Failure reason (already free of secrets).
 * @return void
 */
function citta_iinsight_send_failure_email( $data, $message ) {
	$to = get_option( CITTA_STRIPE_OPT_ADMIN_EMAIL, '' );
	if ( empty( $to ) || ! is_email( $to ) ) {
		return;
	}

	$subject = sprintf( 'Action needed — iinsight case not created — %s', $data['program_label'] );

	$lines = array(
		'A Stripe payment was received and logged, but the iinsight case could not be created automatically. Please create it manually.',
		'',
		'Program: ' . $data['program_label'],
		'Name: ' . ( '' !== $data['customer_name'] ? $data['customer_name'] : '—' ),
		'Email: ' . ( '' !== $data['customer_email'] ? $data['customer_email'] : '—' ),
		'Phone: ' . ( '' !== $data['customer_phone'] ? $data['customer_phone'] : '—' ),
		'Payment Intent: ' . $data['payment_intent_id'],
		'',
		'Reason: ' . $message,
	);

	// Plain text keeps this readable and avoids any ambiguity in an alert.
	wp_mail( $to, $subject, implode( "\n", $lines ) );
}

/* ---- iinsight settings (registered on the same settings page) ------------ */

add_action( 'admin_init', 'citta_iinsight_register_settings' );

/**
 * Register the single iinsight settings array + its section/field.
 *
 * @return void
 */
function citta_iinsight_register_settings() {
	register_setting(
		CITTA_STRIPE_SETTINGS_GROUP,
		CITTA_STRIPE_OPT_IIN,
		array(
			'type'              => 'array',
			'sanitize_callback' => 'citta_iinsight_sanitize_settings',
			'default'           => array(),
		)
	);

	add_settings_section(
		'citta_iinsight_section',
		'iinsight Integration (Phase 2)',
		'citta_iinsight_section_intro',
		CITTA_STRIPE_SETTINGS_PAGE
	);

	add_settings_field(
		CITTA_STRIPE_OPT_IIN,
		'iinsight Settings',
		'citta_iinsight_render_fields',
		CITTA_STRIPE_SETTINGS_PAGE,
		'citta_iinsight_section'
	);
}

/**
 * Sanitise the iinsight settings array.
 *
 * Password-type fields (client_secret, password) follow the same "blank keeps
 * the stored value" rule as the Stripe signing secret, so saving the form never
 * wipes a working secret.
 *
 * @param mixed $input Raw submitted array.
 * @return array<string,string>
 */
function citta_iinsight_sanitize_settings( $input ) {
	$input    = is_array( $input ) ? $input : array();
	$existing = citta_iinsight_settings();

	$clean = array();

	$clean['enable'] = empty( $input['enable'] ) ? '' : '1';
	$clean['env']    = ( isset( $input['env'] ) && 'production' === $input['env'] ) ? 'production' : 'uat';

	// Plain text / numeric-ish ID fields.
	foreach ( array( 'client_id', 'username', 'business_division_id', 'service_contract_id', 'finance_template_id', 'team_id', 'assigned_to' ) as $key ) {
		$clean[ $key ] = isset( $input[ $key ] ) ? sanitize_text_field( $input[ $key ] ) : '';
	}

	// Secrets: keep existing value if the field was left blank.
	foreach ( array( 'client_secret', 'password' ) as $key ) {
		$submitted = isset( $input[ $key ] ) ? trim( (string) $input[ $key ] ) : '';
		$clean[ $key ] = ( '' !== $submitted ) ? $submitted : ( isset( $existing[ $key ] ) ? $existing[ $key ] : '' );
	}

	// If credentials changed, drop any cached token so we re-login next time.
	delete_transient( CITTA_STRIPE_IIN_TOKEN_TRANSIENT );

	return $clean;
}

/**
 * Intro text for the iinsight settings section.
 *
 * @return void
 */
function citta_iinsight_section_intro() {
	echo '<p style="max-width:640px;color:#50555a;">When enabled, a successful payment automatically creates a client case in iinsight. Use the UAT sandbox first. Look up the ID values with the iinsight List endpoints (Business Divisions, Service Contracts, Finance Templates).</p>';
}

/**
 * Render all iinsight settings inputs (one array option, name="opt[key]").
 *
 * @return void
 */
function citta_iinsight_render_fields() {
	$s        = citta_iinsight_settings();
	$opt      = CITTA_STRIPE_OPT_IIN;
	$has_sec  = ! empty( $s['client_secret'] );
	$has_pass = ! empty( $s['password'] );

	// Small helper to print a labelled text input bound to the array option.
	$text = function ( $key, $label, $value, $placeholder = '' ) use ( $opt ) {
		printf(
			'<tr><th scope="row"><label>%s</label></th><td><input type="text" name="%s[%s]" value="%s" class="regular-text" placeholder="%s" /></td></tr>',
			esc_html( $label ),
			esc_attr( $opt ),
			esc_attr( $key ),
			esc_attr( $value ),
			esc_attr( $placeholder )
		);
	};
	?>
	<table class="form-table" role="presentation"><tbody>
		<tr>
			<th scope="row"><label>Enable integration</label></th>
			<td>
				<label>
					<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[enable]" value="1" <?php checked( ! empty( $s['enable'] ) ); ?> />
					Create an iinsight case automatically on each successful payment.
				</label>
			</td>
		</tr>
		<tr>
			<th scope="row"><label>Environment</label></th>
			<td>
				<label style="margin-right:16px;"><input type="radio" name="<?php echo esc_attr( $opt ); ?>[env]" value="uat" <?php checked( 'production' !== $s['env'] ); ?> /> UAT (sandbox)</label>
				<label><input type="radio" name="<?php echo esc_attr( $opt ); ?>[env]" value="production" <?php checked( 'production' === $s['env'] ); ?> /> Production</label>
			</td>
		</tr>

		<?php $text( 'client_id', 'Client ID (Basic Auth user)', $s['client_id'], 'generated on iinsight platform' ); ?>
		<tr>
			<th scope="row"><label>Client Secret (Basic Auth pass)</label></th>
			<td>
				<input type="password" name="<?php echo esc_attr( $opt ); ?>[client_secret]" value="" autocomplete="new-password" class="regular-text" placeholder="<?php echo $has_sec ? 'Stored — leave blank to keep' : 'client secret'; ?>" />
			</td>
		</tr>
		<?php $text( 'username', 'iinsight Username', $s['username'], 'service-account user login' ); ?>
		<tr>
			<th scope="row"><label>iinsight Password</label></th>
			<td>
				<input type="password" name="<?php echo esc_attr( $opt ); ?>[password]" value="" autocomplete="new-password" class="regular-text" placeholder="<?php echo $has_pass ? 'Stored — leave blank to keep' : 'service-account password'; ?>" />
			</td>
		</tr>

		<?php
		$text( 'business_division_id', 'Business Division ID', $s['business_division_id'], 'e.g. 1' );
		$text( 'service_contract_id', 'Service Contract ID', $s['service_contract_id'], 'e.g. 35' );
		$text( 'finance_template_id', 'Finance Template ID', $s['finance_template_id'], 'e.g. 94' );
		$text( 'team_id', 'Team ID', $s['team_id'], 'e.g. 4228' );
		$text( 'assigned_to', 'Assigned-to User ID', $s['assigned_to'], 'e.g. 132' );
		?>
	</tbody></table>
	<p class="description">Secrets are never displayed back or written to logs. Leaving a secret field blank keeps the stored value.</p>
	<?php
}
