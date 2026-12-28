<?php
/*
	* Two-step verification (two-factor authentication) for logins.
	* Methods: an authenticator app (TOTP, classes/two_factor_totp.php), a code sent by e-mail, and one-time backup codes.
	*
	* How a login is stopped: when the password is right, wp_signon() starts a session and fires "wp_login". At that point the
	* session it just started is destroyed (so the cookies already sent cannot be reused) and a short-lived pending login is kept
	* in a transient, identified by an HttpOnly cookie. Only a correct code sets the real login cookie.
	* This covers Pie Register's login forms (shortcode, widget, the wp-login.php takeover, administrators included) and the normal
	* wp-login.php. Password logins over XML-RPC and the REST API are refused for accounts that use it; application passwords still
	* work unless turned off.
	*
	* Settings: Settings > Security > Two-Factor. Users set it up on their profile (Pie Register profile page, [pie_register_2fa],
	* wp-admin > Profile). Administrators can reset it for a user on that user's wp-admin profile.
	* Emergency switch: define( 'PIEREG_DISABLE_2FA', true ); in wp-config.php.
	* The same module as in Pie Register Premium (same options and user meta, so settings and set-ups carry over when a site
	* moves between the two). In Basic every part of it is available.
*/
if( ! defined( 'ABSPATH' ) ) exit;

require_once( dirname( __FILE__ ) . '/two_factor_totp.php' );

if( ! class_exists( 'PieReg_Two_Factor' ) ){

	class PieReg_Two_Factor {

		const OPTION		= 'piereg_2fa_options';
		const M_TOTP		= 'piereg_2fa_totp';		// array( secret => encrypted Base32 secret, added => timestamp )
		const M_TOTP_LAST	= 'piereg_2fa_totp_last';	// last time step used, so a code works only once
		const M_EMAIL		= 'piereg_2fa_email';		// timestamp the e-mail method was turned on
		const M_BACKUP		= 'piereg_2fa_backup';		// array of hashed backup codes
		const M_DEVICES		= 'piereg_2fa_devices';		// array( token hash => expiry ) of remembered devices
		const M_GRACE		= 'piereg_2fa_grace';		// logins used without two-step verification while it is required
		const M_FAIL		= 'piereg_2fa_fail';		// array( count, since ) of wrong codes
		const M_SETUP		= 'piereg_2fa_setup';		// profile setup in progress
		const COOKIE		= 'piereg_2fa_pending';
		const DEVICE_COOKIE	= 'piereg_2fa_device_';
		const MAIL_TYPE		= 'two_factor_code';

		const PENDING_TTL	= 900;	// a pending login lasts 15 minutes
		const CODE_TTL		= 600;	// an e-mailed code lasts 10 minutes
		const MAX_ATTEMPTS	= 5;	// wrong codes per pending login
		const FAIL_LIMIT	= 10;	// wrong codes per account ...
		const FAIL_WINDOW	= 900;	// ... in 15 minutes
		const RESEND_WAIT	= 60;
		const MAX_SENDS		= 5;
		const BACKUP_COUNT	= 10;
		const MAX_DEVICES	= 10;

		var $app_password_users = array();	// users an application password signed in during this request
		var $completing		= false;	// true while our own successful login fires "wp_login"
		var $session_tokens	= array();	// sessions started in this request
		var $let_through	= array();	// users already allowed in this request (Pie Register fires "wp_login" twice per login)
		var $settings_notice = null;

		function __construct(){
			// Login
			add_action( 'set_logged_in_cookie', array( $this, 'remember_session_token' ), 10, 6 );
			add_action( 'wp_login', array( $this, 'intercept_login' ), -9999, 2 );
			add_action( 'application_password_did_authenticate', array( $this, 'note_app_password_login' ) );
			add_filter( 'authenticate', array( $this, 'block_api_password_login' ), 99 );
			add_filter( 'wp_is_application_passwords_available_for_user', array( $this, 'app_passwords_for_user' ), 10, 2 );
			add_action( 'init', array( $this, 'handle_challenge_post' ), 1 );
			add_action( 'login_init', array( $this, 'render_wp_login' ), 0 );
			add_filter( 'piereg_2fa_login_form', array( $this, 'login_form_html' ), 10, 2 );
			add_filter( 'login_message', array( $this, 'wp_login_message' ) );
			add_filter( 'piereg_login_redirect_error_messages', array( $this, 'login_redirect_messages' ) );
			add_action( 'login_enqueue_scripts', array( $this, 'enqueue_login_assets' ) );
			add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_login_assets' ) );
			// E-mail template (Email Notifications > User Notification)
			add_filter( 'option_pie_user_email_types', array( $this, 'add_email_type' ) );
			add_filter( 'option_' . OPTION_PIE_REGISTER, array( $this, 'add_email_defaults' ) );
			// Profile
			add_filter( 'piereg_after_profile_printed', array( $this, 'append_to_profile' ) );
			add_shortcode( 'pie_register_2fa', array( $this, 'shortcode' ) );
			add_action( 'show_user_profile', array( $this, 'wp_profile_section' ) );
			add_action( 'edit_user_profile', array( $this, 'wp_profile_section' ) );
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
			add_action( 'wp_ajax_piereg_2fa_profile', array( $this, 'ajax_profile' ) );
			add_action( 'admin_notices', array( $this, 'grace_notice' ) );
			add_action( 'profile_update', array( $this, 'forget_devices_on_password_change' ), 10, 2 );
			add_action( 'after_password_reset', array( $this, 'forget_devices_after_reset' ) );
			// Settings (Settings > Security > Two-Factor)
			add_action( 'piereg_security_two_factor_page', array( $this, 'render_settings' ) );
			add_action( 'admin_init', array( $this, 'save_settings' ) );
			add_action( 'pie_uninstall_base', array( $this, 'uninstall' ) );
		}

		/* ------------------------------------------------------------------
			* Settings and state
		------------------------------------------------------------------ */
		/* Kept so the code matches Premium's copy of this module; nothing here needs a licence in Basic */
		function is_pro(){
			return true;
		}

		function get_options(){
			$o = get_option( self::OPTION );
			$o = wp_parse_args( is_array( $o ) ? $o : array(), array( 'enable' => 0, 'methods' => array( 'totp', 'email' ), 'roles' => array(), 'grace_logins' => 3, 'remember_days' => 30, 'app_passwords' => 1 ) );
			$o['methods']	= array_values( array_intersect( array( 'totp', 'email' ), (array) $o['methods'] ) );
			$o['roles']		= array_values( array_map( 'strval', (array) $o['roles'] ) );
			return $o;
		}

		function is_active(){
			if( defined( 'PIEREG_DISABLE_2FA' ) && PIEREG_DISABLE_2FA ){
				return false;
			}
			$o = $this->get_options();
			return ! empty( $o['enable'] );
		}

		function can_set_up(){
			return $this->is_active() && $this->is_pro();
		}

		/* The methods this user has turned on that the site allows, authenticator app first */
		function user_methods( $user_id ){
			$o = $this->get_options();
			$out = array();
			if( in_array( 'totp', $o['methods'], true ) && $this->totp_secret( $user_id ) !== '' ){
				$out[] = 'totp';
			}
			if( in_array( 'email', $o['methods'], true ) && get_user_meta( $user_id, self::M_EMAIL, true ) ){
				$out[] = 'email';
			}
			return $out;
		}

		function backup_left( $user_id ){
			$codes = get_user_meta( $user_id, self::M_BACKUP, true );
			return is_array( $codes ) ? count( $codes ) : 0;
		}

		function required_for( $user ){
			if( ! $this->is_pro() || ! ( $user instanceof WP_User ) ){
				return false;
			}
			$o = $this->get_options();
			return (bool) array_intersect( (array) $user->roles, $o['roles'] );
		}

		function grace_left( $user ){
			$o = $this->get_options();
			return max( 0, (int) $o['grace_logins'] - (int) get_user_meta( $user->ID, self::M_GRACE, true ) );
		}

		function method_name( $method ){
			$names = array(
				'totp'		=> __( 'Authenticator app', 'pie-register' ),
				'email'		=> __( 'E-mail code', 'pie-register' ),
				'backup'	=> __( 'Backup code', 'pie-register' ),
			);
			return isset( $names[ $method ] ) ? $names[ $method ] : $method;
		}

		/* ------------------------------------------------------------------
			* Secrets and codes
		------------------------------------------------------------------ */
		function crypto_key(){
			return sodium_crypto_generichash( wp_salt( 'auth' ) . '|piereg_2fa', '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
		}

		function encrypt( $plain ){
			$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			return base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, $this->crypto_key() ) );
		}

		function decrypt( $stored ){
			$raw = base64_decode( (string) $stored, true );
			if( $raw === false || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ){
				return '';
			}
			$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $this->crypto_key() );
			return $plain === false ? '' : $plain;
		}

		function totp_secret( $user_id ){
			$t = get_user_meta( $user_id, self::M_TOTP, true );
			return ( is_array( $t ) && ! empty( $t['secret'] ) ) ? $this->decrypt( $t['secret'] ) : '';
		}

		function verify_totp( $user_id, $code ){
			$secret = $this->totp_secret( $user_id );
			if( $secret === '' ){
				return false;
			}
			$step = PieReg_TOTP::verify( $secret, $code, (int) get_user_meta( $user_id, self::M_TOTP_LAST, true ) );
			if( $step === false ){
				return false;
			}
			update_user_meta( $user_id, self::M_TOTP_LAST, $step );
			return true;
		}

		/* True when the code is right but was already used: the app still shows it until its 30 seconds are up */
		function totp_code_was_used( $user_id, $code ){
			$secret = $this->totp_secret( $user_id );
			if( $secret === '' ){
				return false;
			}
			$step = PieReg_TOTP::verify( $secret, $code );
			return $step !== false && $step <= (int) get_user_meta( $user_id, self::M_TOTP_LAST, true );
		}

		/* '' for a code that is not exactly 6 digits, so it never matches a stored hash */
		function hash_code( $code ){
			$code = PieReg_TOTP::clean_code( $code );
			return $code === '' ? '' : hash_hmac( 'sha256', $code, wp_salt( 'auth' ) . '|piereg_2fa_email' );
		}

		function random_digits(){
			return str_pad( (string) random_int( 0, 999999 ), 6, '0', STR_PAD_LEFT );
		}

		/* A backup code as xxxx-xxxx or xxxxxxxx (spaces allowed); anything else, such as extra characters, returns '' */
		function normalise_backup( $code ){
			$code = strtolower( preg_replace( '/\s+/', '', (string) $code ) );
			return preg_match( '/^([a-z0-9]{4})-?([a-z0-9]{4})$/', $code, $m ) ? $m[1] . $m[2] : '';
		}

		/* New backup codes replace the old ones; the plain codes are returned to be shown once */
		function new_backup_codes( $user_id ){
			$alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
			$plain = $hashes = array();
			for( $i = 0; $i < self::BACKUP_COUNT; $i++ ){
				$code = '';
				for( $j = 0; $j < 8; $j++ ){
					$code .= $alphabet[ random_int( 0, strlen( $alphabet ) - 1 ) ];
				}
				$plain[]	= substr( $code, 0, 4 ) . '-' . substr( $code, 4 );
				$hashes[]	= wp_hash_password( $code );
			}
			update_user_meta( $user_id, self::M_BACKUP, $hashes );
			return $plain;
		}

		function use_backup_code( $user_id, $code ){
			$code	= $this->normalise_backup( $code );
			$hashes	= get_user_meta( $user_id, self::M_BACKUP, true );
			if( strlen( $code ) !== 8 || ! is_array( $hashes ) ){
				return false;
			}
			foreach( $hashes as $i => $hash ){
				if( wp_check_password( $code, $hash ) ){
					unset( $hashes[ $i ] );
					update_user_meta( $user_id, self::M_BACKUP, array_values( $hashes ) );
					return true;
				}
			}
			return false;
		}

		/* Wrong codes per account: after FAIL_LIMIT in FAIL_WINDOW seconds no code is accepted until the window ends */
		function locked_for( $user_id ){
			$f = get_user_meta( $user_id, self::M_FAIL, true );
			if( ! is_array( $f ) || empty( $f['since'] ) || time() - (int) $f['since'] > self::FAIL_WINDOW ){
				return 0;
			}
			return (int) $f['count'] >= self::FAIL_LIMIT ? (int) $f['since'] + self::FAIL_WINDOW - time() : 0;
		}

		function record_failure( $user_id ){
			$f = get_user_meta( $user_id, self::M_FAIL, true );
			if( ! is_array( $f ) || empty( $f['since'] ) || time() - (int) $f['since'] > self::FAIL_WINDOW ){
				$f = array( 'count' => 0, 'since' => time() );
			}
			$f['count'] = (int) $f['count'] + 1;
			update_user_meta( $user_id, self::M_FAIL, $f );
		}

		/* ------------------------------------------------------------------
			* Cookies, pending logins and remembered devices
		------------------------------------------------------------------ */
		function set_cookie( $name, $value, $expire ){
			if( $value === '' ){
				unset( $_COOKIE[ $name ] );
			}else{
				$_COOKIE[ $name ] = $value;
			}
			if( headers_sent() ){
				return;
			}
			foreach( array_unique( array( COOKIEPATH, SITECOOKIEPATH ) ) as $path ){
				if( PHP_VERSION_ID >= 70300 ){
					setcookie( $name, $value, array( 'expires' => $expire, 'path' => $path, 'domain' => COOKIE_DOMAIN ? COOKIE_DOMAIN : '', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
				}else{
					setcookie( $name, $value, $expire, $path . '; samesite=Lax', COOKIE_DOMAIN, is_ssl(), true );
				}
			}
		}

		function pending_key( $token ){
			return 'piereg_2fa_' . substr( hash( 'sha256', $token ), 0, 40 );
		}

		/* The pending login of this browser, or null. $token is filled in. */
		function pending( &$token = null ){
			$token = isset( $_COOKIE[ self::COOKIE ] ) ? preg_replace( '/[^a-f0-9]/', '', (string) $_COOKIE[ self::COOKIE ] ) : '';
			if( strlen( $token ) !== 64 ){
				return null;
			}
			$p = get_transient( $this->pending_key( $token ) );
			return ( is_array( $p ) && ! empty( $p['user'] ) && (int) $p['created'] + self::PENDING_TTL > time() ) ? $p : null;
		}

		function save_pending( $token, $p ){
			set_transient( $this->pending_key( $token ), $p, max( 60, (int) $p['created'] + self::PENDING_TTL - time() ) );
		}

		function drop_pending( $token ){
			delete_transient( $this->pending_key( $token ) );
			$this->set_cookie( self::COOKIE, '', time() - YEAR_IN_SECONDS );
		}

		function flash( &$p, $text, $type = 'error' ){
			$p['flash'] = array( 'type' => $type, 'text' => $text );
		}

		function device_remembered( $user_id ){
			$name = self::DEVICE_COOKIE . $user_id;
			$o = $this->get_options();
			if( empty( $_COOKIE[ $name ] ) || (int) $o['remember_days'] < 1 ){
				return false;
			}
			$devices = get_user_meta( $user_id, self::M_DEVICES, true );
			$hash = hash( 'sha256', (string) $_COOKIE[ $name ] );
			return is_array( $devices ) && isset( $devices[ $hash ] ) && (int) $devices[ $hash ] > time();
		}

		function remember_device( $user_id ){
			$o = $this->get_options();
			$days = (int) $o['remember_days'];
			if( $days < 1 ){
				return;
			}
			$token = bin2hex( random_bytes( 32 ) );
			$devices = get_user_meta( $user_id, self::M_DEVICES, true );
			$devices = is_array( $devices ) ? array_filter( $devices, function( $exp ){ return (int) $exp > time(); } ) : array();
			arsort( $devices );
			$devices = array_slice( $devices, 0, self::MAX_DEVICES - 1, true );
			$devices[ hash( 'sha256', $token ) ] = time() + $days * DAY_IN_SECONDS;
			update_user_meta( $user_id, self::M_DEVICES, $devices );
			$this->set_cookie( self::DEVICE_COOKIE . $user_id, $token, time() + $days * DAY_IN_SECONDS );
		}

		function devices_count( $user_id ){
			$devices = get_user_meta( $user_id, self::M_DEVICES, true );
			return is_array( $devices ) ? count( array_filter( $devices, function( $exp ){ return (int) $exp > time(); } ) ) : 0;
		}

		function forget_devices_on_password_change( $user_id, $old ){
			$new = get_userdata( $user_id );
			if( $new && is_object( $old ) && isset( $old->user_pass ) && $new->user_pass !== $old->user_pass ){
				delete_user_meta( $user_id, self::M_DEVICES );
			}
		}

		function forget_devices_after_reset( $user ){
			if( is_object( $user ) && ! empty( $user->ID ) ){
				delete_user_meta( $user->ID, self::M_DEVICES );
			}
		}

		/* ------------------------------------------------------------------
			* Stopping the login
		------------------------------------------------------------------ */
		function remember_session_token( $cookie, $expire, $expiration, $user_id, $scheme, $token = '' ){
			if( ! $this->completing && $token !== '' ){
				$this->session_tokens[] = array( (int) $user_id, (string) $token );
			}
		}

		function is_api_request(){
			return ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST );
		}

		/* Where the login came from: Pie Register's form ("pr"), wp-login.php ("wp") or something else ("other") */
		function login_origin(){
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- only reads which form was used; that form checked its own nonce
			if( isset( $_POST['piereg_login_form_nonce'] ) || ( isset( $_POST['social_site'] ) && $_POST['social_site'] === 'true' ) || ! empty( $_POST['piereg_login_after_registration'] ) ){
				return 'pr';
			}
			// phpcs:enable
			return ( isset( $GLOBALS['pagenow'] ) && $GLOBALS['pagenow'] === 'wp-login.php' ) ? 'wp' : 'other';
		}

		function current_url(){
			global $pie_register;
			if( is_object( $pie_register ) && method_exists( $pie_register, 'piereg_get_current_url' ) ){
				return $pie_register->piereg_get_current_url();
			}
			return home_url( add_query_arg( array() ) );
		}

		function challenge_url( $origin ){
			$url = ( $origin === 'pr' ) ? $this->current_url() : wp_login_url();
			$url = remove_query_arg( array( 'piereg_2fa', 'piereg_2fa_msg', 'pr_key', 'pr_invalid_username', 'action', 'reference_key', 'security_token', 'loggedout' ), $url );
			return add_query_arg( 'piereg_2fa', '1', $url );
		}

		function intercept_login( $user_login, $user = null ){
			if( $this->completing || ! $this->is_active() || $this->is_api_request() ){
				return;
			}
			if( ! ( $user instanceof WP_User ) ){
				$user = get_user_by( 'login', $user_login );
				if( ! $user ){
					return;
				}
			}
			if( isset( $this->let_through[ $user->ID ] ) ){
				return;
			}
			$origin = $this->login_origin();
			$admin	= in_array( 'administrator', (array) $user->roles, true );
			// Pie Register refuses accounts that are not active right after this; leave that to it
			if( $origin === 'pr' && ! $admin && (string) get_user_meta( $user->ID, 'active', true ) === '0' ){
				return;
			}
			$methods = $this->user_methods( $user->ID );
			$mode	 = 'verify';
			if( empty( $methods ) ){
				if( ! $this->required_for( $user ) ){
					return;
				}
				if( $this->grace_left( $user ) > 0 ){
					update_user_meta( $user->ID, self::M_GRACE, (int) get_user_meta( $user->ID, self::M_GRACE, true ) + 1 );
					$this->let_through[ $user->ID ] = true;
					return;
				}
				$mode = 'setup';
			}elseif( $this->device_remembered( $user->ID ) ){
				$this->let_through[ $user->ID ] = true;
				return;
			}

			$this->end_session( $user->ID );

			// phpcs:disable WordPress.Security.NonceVerification -- values of the login form that was just accepted
			$redirect = isset( $_REQUEST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ) : '';
			$remember = ! empty( $_POST['rememberme'] );
			$social	  = isset( $_POST['social_site'] ) && $_POST['social_site'] === 'true';
			// phpcs:enable
			if( $redirect === '' && $origin === 'other' ){
				$redirect = (string) wp_get_referer();
			}
			$token = bin2hex( random_bytes( 32 ) );
			$p = array(
				'user'		=> $user->ID,
				'mode'		=> $mode,
				'origin'	=> $origin,
				'method'	=> $methods ? $methods[0] : '',
				'remember'	=> $remember,
				'redirect'	=> $redirect,
				'admin'		=> $admin,
				'social'	=> $social,
				'attempts'	=> 0,
				'created'	=> time(),
			);
			$this->save_pending( $token, $p );
			$this->set_cookie( self::COOKIE, $token, 0 );
			if( $p['method'] === 'email' ){
				$this->send_login_code( $token, $p );
			}

			$url = $this->challenge_url( $origin );
			if( wp_doing_ajax() ){
				wp_send_json_error( array( 'message' => __( 'Please complete two-step verification.', 'pie-register' ), 'redirect' => $url ) );
			}
			wp_safe_redirect( $url );
			exit;
		}

		/* End the session wp_signon() just started: destroy its token (the cookies already sent stop working) and clear the cookies */
		function end_session( $user_id ){
			foreach( $this->session_tokens as $t ){
				WP_Session_Tokens::get_instance( $t[0] )->destroy( $t[1] );
			}
			$this->session_tokens = array();
			wp_clear_auth_cookie();
			wp_set_current_user( 0 );
		}

		function note_app_password_login( $user ){
			if( $user instanceof WP_User ){
				$this->app_password_users[ $user->ID ] = true;
			}
		}

		/* XML-RPC and REST API logins with the account password are refused for accounts that use two-step verification */
		function block_api_password_login( $user ){
			if( ! ( $user instanceof WP_User ) || ! $this->is_active() || ! $this->is_api_request() ){
				return $user;
			}
			$o = $this->get_options();
			// Only when this user signed in with one of their own application passwords, not when any application password was used in the request
			if( ! empty( $o['app_passwords'] ) && ! empty( $this->app_password_users[ $user->ID ] ) ){
				return $user;
			}
			if( $this->user_methods( $user->ID ) ){
				return new WP_Error( 'piereg_2fa_required', __( 'This account uses two-step verification. Sign in through the website, or use an application password here.', 'pie-register' ) );
			}
			// Until the required set-up is done, password logins over the API are refused. The grace logins are counted on the website
			// only: XML-RPC signs in again on every request, so letting API logins through would never use them up
			if( $this->required_for( $user ) ){
				return new WP_Error( 'piereg_2fa_setup_required', __( 'This account must set up two-step verification. Sign in through the website to set it up first.', 'pie-register' ) );
			}
			return $user;
		}

		/* App API keys (pie/v1) are issued after a password login, so they are refused for accounts that use two-step verification
		   or must set it up, also when the key was issued before */
		function api_key_allowed( $user_id ){
			if( ! $this->is_active() ){
				return true;
			}
			$user = get_userdata( (int) $user_id );
			if( ! $user ){
				return false;
			}
			return ! $this->user_methods( $user->ID ) && ! $this->required_for( $user );
		}

		/* Drop the user's App API key, so a key issued before two-step verification was set up or reset stops working */
		function revoke_api_key( $user_id ){
			delete_user_meta( (int) $user_id, 'auth_key_nonce' );
		}

		/* "Not allowed": application passwords stop working for accounts that use two-step verification. WordPress then refuses them
		   on the REST API and XML-RPC, refuses new ones and shows the profile section as unavailable */
		function app_passwords_for_user( $available, $user ){
			if( ! $available || ! ( $user instanceof WP_User ) || ! $this->is_active() ){
				return $available;
			}
			$o = $this->get_options();
			if( empty( $o['app_passwords'] ) && $this->user_methods( $user->ID ) ){
				return false;
			}
			return $available;
		}

		/* ------------------------------------------------------------------
			* The second step: handling the form
		------------------------------------------------------------------ */
		function messages(){
			return array(
				'expired'	=> __( 'Your verification step expired. Please log in again.', 'pie-register' ),
				'cancel'	=> __( 'Login cancelled.', 'pie-register' ),
				'attempts'	=> __( 'Too many wrong codes. Please log in again.', 'pie-register' ),
			);
		}

		function to_login( $origin, $reason ){
			$m = $this->messages();
			if( $origin === 'pr' ){
				$url = remove_query_arg( array( 'piereg_2fa', 'pr_key', 'pr_invalid_username' ), $this->current_url() );
				// A fixed code, not the text: login_form.php looks the message up (login_redirect_messages())
				$url = add_query_arg( array( 'pr_invalid_username' => 'true', 'pr_key' => isset( $m[ $reason ] ) ? '2fa_' . $reason : 'invalid_username' ), $url );
			}else{
				$url = add_query_arg( 'piereg_2fa_msg', $reason, wp_login_url() );
			}
			wp_safe_redirect( $url );
			exit;
		}

		/* Messages for the pr_key codes to_login() sends to the Pie Register login form. */
		function login_redirect_messages( $messages ){
			foreach( $this->messages() as $key => $text ){
				$messages[ '2fa_' . $key ] = $text;
			}
			return $messages;
		}

		function wp_login_message( $message ){
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- picks a fixed message
			$key = isset( $_GET['piereg_2fa_msg'] ) ? sanitize_key( $_GET['piereg_2fa_msg'] ) : '';
			$m = $this->messages();
			if( isset( $m[ $key ] ) ){
				$message .= '<div id="login_error" class="notice notice-error"><p>' . esc_html( $m[ $key ] ) . '</p></div>';
			}
			return $message;
		}

		function nonce_action( $token ){
			return 'piereg_2fa|' . substr( hash( 'sha256', $token ), 0, 16 );
		}

		function handle_challenge_post(){
			if( empty( $_POST['piereg_2fa_do'] ) ){
				return;
			}
			$token = '';
			$p = $this->pending( $token );
			$back_origin = ( isset( $GLOBALS['pagenow'] ) && $GLOBALS['pagenow'] === 'wp-login.php' ) ? 'wp' : 'pr';
			if( ! $p ){
				$this->to_login( $back_origin, 'expired' );
			}
			if( ! isset( $_POST['piereg_2fa_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['piereg_2fa_nonce'] ) ), $this->nonce_action( $token ) ) ){
				$this->flash( $p, __( 'The page expired. Please try again.', 'pie-register' ) );
				$this->save_pending( $token, $p );
				$this->back_to_challenge();
			}
			$do		= sanitize_key( wp_unslash( $_POST['piereg_2fa_do'] ) );
			$code	= isset( $_POST['piereg_2fa_code'] ) ? sanitize_text_field( wp_unslash( $_POST['piereg_2fa_code'] ) ) : '';
			$uid	= (int) $p['user'];
			$user	= get_userdata( $uid );
			if( ! $user ){
				$this->drop_pending( $token );
				$this->to_login( $p['origin'], 'expired' );
			}
			unset( $p['flash'] );

			switch( $do ){
				case 'cancel':
					$this->drop_pending( $token );
					$this->to_login( $p['origin'], 'cancel' );
					break;

				case 'use_totp':
				case 'use_email':
				case 'use_backup':
					$want = substr( $do, 4 );
					if( $want === 'backup' ? $this->backup_left( $uid ) > 0 : in_array( $want, $this->user_methods( $uid ), true ) ){
						$p['method'] = $want;
						if( $want === 'email' && empty( $p['email_hash'] ) ){
							$this->mail_result( $p, $this->send_login_code( $token, $p ) );
						}
					}
					break;

				case 'resend':
					$this->mail_result( $p, $this->send_login_code( $token, $p ) );
					break;

				case 'verify':
					$p['remember_device'] = ! empty( $_POST['piereg_2fa_remember'] );
					if( $this->check_attempt( $p, $uid ) ){
						$ok = false;
						if( $p['method'] === 'totp' && in_array( 'totp', $this->user_methods( $uid ), true ) ){
							$ok = $this->verify_totp( $uid, $code );
						}elseif( $p['method'] === 'email' && in_array( 'email', $this->user_methods( $uid ), true ) ){
							$ok = $this->check_mailed_code( $p, $code );
						}elseif( $p['method'] === 'backup' ){
							$ok = $this->use_backup_code( $uid, $code );
						}
						if( $ok ){
							$this->complete( $token, $p, $user );
						}
						if( $p['method'] === 'totp' && $this->totp_code_was_used( $uid, $code ) ){
							$this->wrong_code( $token, $p, $uid, __( 'That code was already used. Wait for the next code in your app, then enter it.', 'pie-register' ) );
						}
						$this->wrong_code( $token, $p, $uid );
					}
					break;

				/* Set-up during login, when the account's role requires two-step verification */
				case 'setup_totp':
				case 'setup_email':
					if( $p['mode'] === 'setup' ){
						$o = $this->get_options();
						$want = substr( $do, 6 );
						if( in_array( $want, $o['methods'], true ) ){
							$p['setup'] = $want;
							if( $want === 'totp' && empty( $p['setup_secret'] ) ){
								$p['setup_secret'] = PieReg_TOTP::new_secret();
							}
							if( $want === 'email' && empty( $p['email_hash'] ) ){
								$this->mail_result( $p, $this->send_login_code( $token, $p ) );
							}
						}
					}
					break;

				case 'setup_back':
					unset( $p['setup'] );
					break;

				case 'setup_verify':
					if( $p['mode'] === 'setup' && ! empty( $p['setup'] ) && $this->check_attempt( $p, $uid ) ){
						$ok = false;
						if( $p['setup'] === 'totp' && ! empty( $p['setup_secret'] ) ){
							$step = PieReg_TOTP::verify( $p['setup_secret'], $code );
							if( $step !== false ){
								update_user_meta( $uid, self::M_TOTP, array( 'secret' => $this->encrypt( $p['setup_secret'] ), 'added' => time() ) );
								update_user_meta( $uid, self::M_TOTP_LAST, $step );
								$ok = true;
							}
						}elseif( $p['setup'] === 'email' && $this->check_mailed_code( $p, $code ) ){
							update_user_meta( $uid, self::M_EMAIL, time() );
							$ok = true;
						}
						if( ! $ok ){
							$this->wrong_code( $token, $p, $uid );
						}
						delete_user_meta( $uid, self::M_GRACE );
						$p['mode']	= 'codes';
						$p['codes']	= $this->new_backup_codes( $uid );
						unset( $p['setup_secret'], $p['email_hash'] );
					}
					break;

				case 'codes_done':
					if( $p['mode'] === 'codes' ){
						$this->complete( $token, $p, $user );
					}
					break;
			}
			$this->save_pending( $token, $p );
			$this->back_to_challenge();
		}

		function back_to_challenge(){
			wp_safe_redirect( add_query_arg( 'piereg_2fa', '1', remove_query_arg( 'piereg_2fa', $this->current_url() ) ) );
			exit;
		}

		/* False (with a message) when the account is temporarily locked */
		function check_attempt( &$p, $uid ){
			$wait = $this->locked_for( $uid );
			if( $wait > 0 ){
				/* translators: %d: minutes */
				$this->flash( $p, sprintf( __( 'Too many wrong codes for this account. Please try again in %d minutes.', 'pie-register' ), max( 1, (int) ceil( $wait / 60 ) ) ) );
				return false;
			}
			return true;
		}

		function wrong_code( $token, &$p, $uid, $message = '' ){
			$this->record_failure( $uid );
			$p['attempts'] = (int) $p['attempts'] + 1;
			if( $p['attempts'] >= self::MAX_ATTEMPTS ){
				$this->drop_pending( $token );
				$this->to_login( $p['origin'], 'attempts' );
			}
			$this->flash( $p, $message !== '' ? $message : __( 'That code is not right. Please try again.', 'pie-register' ) );
			$this->save_pending( $token, $p );
			$this->back_to_challenge();
		}

		function check_mailed_code( &$p, $code ){
			if( empty( $p['email_hash'] ) || (int) $p['email_expires'] < time() ){
				return false;
			}
			if( hash_equals( $p['email_hash'], $this->hash_code( $code ) ) ){
				unset( $p['email_hash'] );
				return true;
			}
			return false;
		}

		function mail_result( &$p, $result ){
			$texts = array(
				'sent'		=> array( 'success', __( 'We sent a new code to your e-mail address.', 'pie-register' ) ),
				/* translators: %d: seconds */
				'wait'		=> array( 'error', sprintf( __( 'Please wait %d seconds before asking for another code.', 'pie-register' ), self::RESEND_WAIT ) ),
				'limit'		=> array( 'error', __( 'Too many codes were sent. Please log in again.', 'pie-register' ) ),
				'failed'	=> array( 'error', __( 'The e-mail could not be sent. Please try another way, or contact the site administrator.', 'pie-register' ) ),
			);
			if( isset( $texts[ $result ] ) ){
				$this->flash( $p, $texts[ $result ][1], $texts[ $result ][0] );
			}
		}

		/* E-mail a new login code for a pending login. Returns sent, wait, limit or failed. */
		function send_login_code( $token, &$p ){
			$now = time();
			if( ! empty( $p['email_sent'] ) && $now - (int) $p['email_sent'] < self::RESEND_WAIT ){
				return 'wait';
			}
			if( (int) ( isset( $p['email_sends'] ) ? $p['email_sends'] : 0 ) >= self::MAX_SENDS ){
				return 'limit';
			}
			$code = $this->random_digits();
			$p['email_hash']	= $this->hash_code( $code );
			$p['email_expires']	= $now + self::CODE_TTL;
			$p['email_sent']	= $now;
			$p['email_sends']	= (int) ( isset( $p['email_sends'] ) ? $p['email_sends'] : 0 ) + 1;
			$this->save_pending( $token, $p );
			return $this->send_code_mail( get_userdata( $p['user'] ), $code ) ? 'sent' : 'failed';
		}

		/* Log the user in for real and send them where the login would have gone */
		function complete( $token, $p, $user ){
			$this->drop_pending( $token );
			delete_user_meta( $user->ID, self::M_FAIL );
			delete_user_meta( $user->ID, self::M_GRACE );
			if( ! empty( $p['remember_device'] ) ){
				$this->remember_device( $user->ID );
			}
			$this->completing = true;
			wp_set_current_user( $user->ID, $user->user_login );
			wp_set_auth_cookie( $user->ID, ! empty( $p['remember'] ), is_ssl() );
			do_action( 'wp_login', $user->user_login, $user );
			do_action( 'piereg_2fa_login_complete', $user, $p );

			global $pie_register;
			if( $p['origin'] === 'pr' && is_object( $pie_register ) ){
				// The same steps Pie Register's checkLogin() takes after a successful login. redirect_to goes back where the login
				// form had it: in $_REQUEST only (its hidden field). A redirect_to in the page address is still in $_GET, because
				// the code screen keeps the login page's address.
				if( $p['redirect'] !== '' ){
					$_REQUEST['redirect_to'] = $p['redirect'];
				}
				$pie_register->set_pr_stats( 'login', 'used' );
				$pie_register->piereg_delete_authentication();
				if( ! empty( $p['admin'] ) ){
					do_action( 'piereg_admin_login_before_redirect_hook', $user );
				}else{
					if( ! empty( $p['social'] ) ){
						do_action( 'pie_register_after_social_login', $user );
					}
					do_action( 'pie_register_after_login', $user );
					do_action( 'piereg_user_login_before_redirect_hook', $user );
				}
				$pie_register->afterLoginPage();
				exit;
			}

			$redirect = $p['redirect'] !== '' ? $p['redirect'] : admin_url();
			$redirect = apply_filters( 'login_redirect', $redirect, $p['redirect'], $user );
			if( ( empty( $redirect ) || $redirect === admin_url() ) && ! $user->has_cap( 'edit_posts' ) ){
				$redirect = $user->has_cap( 'read' ) ? admin_url( 'profile.php' ) : home_url( '/' );
			}
			wp_safe_redirect( $redirect );
			exit;
		}

		/* ------------------------------------------------------------------
			* The second step: the form
		------------------------------------------------------------------ */
		function mask_email( $email ){
			$parts = explode( '@', (string) $email );
			if( count( $parts ) !== 2 ){
				return '';
			}
			return substr( $parts[0], 0, 1 ) . str_repeat( '*', max( 2, min( 6, strlen( $parts[0] ) - 1 ) ) ) . '@' . $parts[1];
		}

		function button( $do, $text, $class = 'piereg-2fa-link' ){
			return '<button type="submit" name="piereg_2fa_do" value="' . esc_attr( $do ) . '" class="' . esc_attr( $class ) . '">' . esc_html( $text ) . '</button>';
		}

		function code_input( $placeholder = '123456' ){
			return '<label for="piereg_2fa_code" class="piereg-2fa-label">' . esc_html__( 'Code', 'pie-register' ) . '</label>'
				. '<input type="text" name="piereg_2fa_code" id="piereg_2fa_code" class="input_fields input piereg-2fa-code" value="" autocomplete="one-time-code"' . ( $placeholder === '123456' ? ' inputmode="numeric" maxlength="6"' : ' maxlength="9"' ) . ' placeholder="' . esc_attr( $placeholder ) . '" />';
		}

		/* Pie Register's login form shows this instead of the login fields while a login waits for its second step */
		function login_form_html( $html, $widget = false ){
			static $shown = false;
			if( $shown ){
				return $html;
			}
			$shown = true;
			$token = '';
			$p = $this->pending( $token );
			if( ! $p ){
				$m = $this->messages();
				return $html . '<p class="piereg_login_error">' . esc_html( $m['expired'] ) . '</p><p><a href="' . esc_url( remove_query_arg( 'piereg_2fa', $this->current_url() ) ) . '">' . esc_html__( 'Back to login', 'pie-register' ) . '</a></p>';
			}
			return $html . $this->form_html( $p, $token );
		}

		/* wp-login.php shows the second step itself, unless Pie Register has taken over that page */
		function render_wp_login(){
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only decides which screen to show
			if( empty( $_GET['piereg_2fa'] ) ){
				return;
			}
			$o = get_option( OPTION_PIE_REGISTER );
			if( is_array( $o ) && ! empty( $o['allow_pr_edit_wplogin'] ) ){
				return;
			}
			$token = '';
			$p = $this->pending( $token );
			if( ! $p ){
				wp_safe_redirect( add_query_arg( 'piereg_2fa_msg', 'expired', wp_login_url() ) );
				exit;
			}
			login_header( __( 'Two-step verification', 'pie-register' ) );
			echo $this->form_html( $p, $token ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts
			login_footer();
			exit;
		}

		function form_html( $p, $token ){
			$user	= get_userdata( $p['user'] );
			$o		= $this->get_options();
			$out	= '<div class="piereg-2fa-box" id="piereg-2fa-box">';
			$out   .= '<h3 class="piereg-2fa-title">' . esc_html__( 'Two-step verification', 'pie-register' ) . '</h3>';
			if( ! empty( $p['flash'] ) ){
				$cls  = $p['flash']['type'] === 'success' ? 'piereg_message' : 'piereg_login_error';
				$out .= '<p class="piereg-2fa-flash ' . esc_attr( $cls ) . '">' . esc_html( $p['flash']['text'] ) . '</p>';
				unset( $p['flash'] );
				$this->save_pending( $token, $p );
			}
			$out .= '<form method="post" class="piereg-2fa-form" action="' . esc_url( add_query_arg( 'piereg_2fa', '1', remove_query_arg( 'piereg_2fa', $this->current_url() ) ) ) . '">';
			$out .= wp_nonce_field( $this->nonce_action( $token ), 'piereg_2fa_nonce', false, false );

			if( $p['mode'] === 'codes' ){
				$out .= '<p>' . esc_html__( 'Two-step verification is now on. Save these backup codes somewhere safe. Each one works once, if you cannot use your usual method.', 'pie-register' ) . '</p>';
				$out .= $this->codes_list( isset( $p['codes'] ) ? $p['codes'] : array() );
				$out .= $this->button( 'codes_done', __( 'I saved my codes, continue', 'pie-register' ), 'button button-primary submit_btn piereg-2fa-submit' );
			}elseif( $p['mode'] === 'setup' ){
				$out .= $this->setup_html( $p, $user, $o );
			}else{
				$methods = $this->user_methods( $p['user'] );
				$method	 = $p['method'];
				if( $method === 'totp' ){
					$out .= '<p>' . esc_html__( 'Open your authenticator app and enter the 6-digit code for this site.', 'pie-register' ) . '</p>';
				}elseif( $method === 'email' ){
					/* translators: 1: masked e-mail address, 2: minutes */
					$out .= '<p>' . esc_html( sprintf( __( 'We sent a 6-digit code to %1$s. It works for %2$d minutes.', 'pie-register' ), $this->mask_email( $user->user_email ), self::CODE_TTL / 60 ) ) . '</p>';
				}else{
					$out .= '<p>' . esc_html__( 'Enter one of your backup codes.', 'pie-register' ) . '</p>';
				}
				if( (int) $o['remember_days'] > 0 ){
					/* translators: %d: days */
					$out .= '<p class="piereg-2fa-remember"><label><input type="checkbox" name="piereg_2fa_remember" value="1" /> ' . esc_html( sprintf( _n( 'Do not ask again on this device for %d day', 'Do not ask again on this device for %d days', (int) $o['remember_days'], 'pie-register' ), (int) $o['remember_days'] ) ) . '</label></p>';
				}
				$out .= $this->code_input( $method === 'backup' ? 'xxxx-xxxx' : '123456' );
				$out .= $this->button( 'verify', __( 'Verify', 'pie-register' ), 'button button-primary submit_btn piereg-2fa-submit' );
				$others = '';
				if( $method === 'email' ){
					$others .= $this->button( 'resend', __( 'Send a new code', 'pie-register' ) );
				}
				foreach( $methods as $m ){
					if( $m !== $method ){
						$others .= $this->button( 'use_' . $m, $m === 'email' ? __( 'E-mail me a code instead', 'pie-register' ) : __( 'Use my authenticator app instead', 'pie-register' ) );
					}
				}
				if( $method !== 'backup' && $this->backup_left( $p['user'] ) > 0 ){
					$others .= $this->button( 'use_backup', __( 'Use a backup code', 'pie-register' ) );
				}
				$out .= '<div class="piereg-2fa-others">' . $others . '</div>';
			}
			$out .= '<div class="piereg-2fa-cancel">' . $this->button( 'cancel', __( 'Cancel and go back to login', 'pie-register' ) ) . '</div>';
			$out .= '</form></div>';
			return $out;
		}

		/* Choosing and confirming a method during login */
		function setup_html( $p, $user, $o ){
			$out = '';
			if( empty( $p['setup'] ) ){
				$out .= '<p>' . esc_html__( 'Your account needs two-step verification. Choose how you want to get your login codes:', 'pie-register' ) . '</p>';
				$out .= '<div class="piereg-2fa-choices">';
				if( in_array( 'totp', $o['methods'], true ) ){
					$out .= $this->button( 'setup_totp', __( 'Authenticator app (recommended)', 'pie-register' ), 'button submit_btn piereg-2fa-choice' );
				}
				if( in_array( 'email', $o['methods'], true ) ){
					$out .= $this->button( 'setup_email', __( 'E-mail me a code', 'pie-register' ), 'button submit_btn piereg-2fa-choice' );
				}
				return $out . '</div>';
			}
			if( $p['setup'] === 'totp' ){
				$out .= $this->totp_setup_html( $p['setup_secret'], $user );
			}else{
				/* translators: %s: masked e-mail address */
				$out .= '<p>' . esc_html( sprintf( __( 'We sent a 6-digit code to %s. Enter it to turn on e-mail codes.', 'pie-register' ), $this->mask_email( $user->user_email ) ) ) . '</p>';
			}
			$out .= $this->code_input();
			$out .= $this->button( 'setup_verify', __( 'Turn on and continue', 'pie-register' ), 'button button-primary submit_btn piereg-2fa-submit' );
			$out .= '<div class="piereg-2fa-others">';
			if( $p['setup'] === 'email' ){
				$out .= $this->button( 'resend', __( 'Send a new code', 'pie-register' ) );
			}
			$out .= $this->button( 'setup_back', __( 'Choose another way', 'pie-register' ) ) . '</div>';
			return $out;
		}

		function totp_setup_html( $secret, $user ){
			$uri = PieReg_TOTP::uri( $secret, $user->user_email ? $user->user_email : $user->user_login, wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES ) );
			return '<ol class="piereg-2fa-steps">'
				. '<li>' . esc_html__( 'Install an authenticator app, such as Google Authenticator, Microsoft Authenticator, Authy or 1Password.', 'pie-register' ) . '</li>'
				. '<li>' . esc_html__( 'Scan this QR code with the app, or type the key in by hand.', 'pie-register' ) . '</li>'
				. '<li>' . esc_html__( 'Enter the 6-digit code the app shows.', 'pie-register' ) . '</li></ol>'
				. '<div class="piereg-2fa-qr" data-otpauth="' . esc_attr( $uri ) . '"></div>'
				. '<p class="piereg-2fa-key">' . esc_html__( 'Key:', 'pie-register' ) . ' <code>' . esc_html( trim( chunk_split( $secret, 4, ' ' ) ) ) . '</code></p>';
		}

		function codes_list( $codes ){
			$out = '<ul class="piereg-2fa-codes" data-filename="' . esc_attr( sanitize_file_name( get_option( 'blogname' ) . '-backup-codes.txt' ) ) . '">';
			foreach( $codes as $c ){
				$out .= '<li><code>' . esc_html( $c ) . '</code></li>';
			}
			return $out . '</ul><div class="piereg-2fa-codes-tools"></div>';
		}

		/* Plugin version plus the newest change time of the 2FA files, so browsers fetch edited files straight away */
		function asset_version(){
			$base = defined( 'PIEREGISTER_VERSION' ) ? PIEREGISTER_VERSION : '4.0.0.2';
			$time = max( (int) @filemtime( PIEREG_DIR_NAME . '/assets/css/piereg_2fa.css' ), (int) @filemtime( PIEREG_DIR_NAME . '/assets/js/piereg_2fa.js' ) );
			return $time ? $base . '.' . $time : $base;
		}

		function enqueue_assets( $with_profile = false ){
			wp_enqueue_style( 'piereg_2fa', PIEREG_PLUGIN_URL . 'assets/css/piereg_2fa.css', array(), $this->asset_version() );
			wp_enqueue_script( 'piereg_qrcode', PIEREG_PLUGIN_URL . 'assets/js/vendor/qrcode.min.js', array(), '1.4.4', true );
			wp_enqueue_script( 'piereg_2fa', PIEREG_PLUGIN_URL . 'assets/js/piereg_2fa.js', array( 'piereg_qrcode' ), $this->asset_version(), true );
			wp_localize_script( 'piereg_2fa', 'piereg2fa', array(
				'ajaxUrl'	=> admin_url( 'admin-ajax.php' ),
				'nonce'		=> $with_profile ? wp_create_nonce( 'piereg_2fa_profile' ) : '',
				'copy'		=> __( 'Copy', 'pie-register' ),
				'copied'	=> __( 'Copied', 'pie-register' ),
				'download'	=> __( 'Download', 'pie-register' ),
				'print'		=> __( 'Print', 'pie-register' ),
				'working'	=> __( 'Please wait…', 'pie-register' ),
				'failed'	=> __( 'Something went wrong. Please reload the page and try again.', 'pie-register' ),
				'confirmOff'	=> __( 'Turn this off?', 'pie-register' ),
				'confirmCodes'	=> __( 'New codes replace your old ones. Continue?', 'pie-register' ),
				'confirmReset'	=> __( 'Turn off two-step verification for this user and delete their backup codes and remembered devices?', 'pie-register' ),
			) );
		}

		function enqueue_login_assets(){
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only decides whether to load the files
			if( ! empty( $_GET['piereg_2fa'] ) ){
				$this->enqueue_assets();
			}
		}

		function enqueue_admin_assets( $hook ){
			if( in_array( $hook, array( 'profile.php', 'user-edit.php' ), true ) ){
				$this->enqueue_assets( true );
			}
		}

		/* ------------------------------------------------------------------
			* Profile: set up, turn off, backup codes, remembered devices
		------------------------------------------------------------------ */
		function append_to_profile( $html ){
			if( ! is_user_logged_in() || ! $this->can_set_up() ){
				return $html;
			}
			return $html . $this->shortcode();
		}

		function shortcode(){
			if( ! is_user_logged_in() || ! $this->can_set_up() ){
				return '';
			}
			$this->enqueue_assets( true );
			return '<div class="piereg_container pieregWrapper">' . $this->profile_html( wp_get_current_user() ) . '</div>';
		}

		function wp_profile_section( $user ){
			if( ! $this->is_active() || ! ( $user instanceof WP_User ) ){
				return;
			}
			if( $user->ID === get_current_user_id() ){
				if( $this->can_set_up() ){
					echo $this->profile_html( $user ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts
				}
			}elseif( current_user_can( 'edit_user', $user->ID ) && current_user_can( 'edit_users' ) ){
				echo $this->admin_view_html( $user ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts
			}
		}

		/* What an administrator sees on someone else's profile */
		function admin_view_html( $user ){
			$methods = $this->user_methods( $user->ID );
			$out = '<div class="piereg-2fa-profile" id="piereg-2fa-profile" data-user="' . esc_attr( $user->ID ) . '">';
			$out .= '<h3 class="piereg-2fa-title">' . esc_html__( 'Two-step verification', 'pie-register' ) . '</h3><div class="piereg-2fa-msg" aria-live="polite"></div>';
			if( $methods ){
				/* translators: %s: list of methods */
				$out .= '<p>' . esc_html( sprintf( __( 'On: %s.', 'pie-register' ), implode( ', ', array_map( array( $this, 'method_name' ), $methods ) ) ) ) . ' ';
				/* translators: 1: backup codes left, 2: remembered devices */
				$out .= esc_html( sprintf( __( '%1$d backup codes left, %2$d remembered devices.', 'pie-register' ), $this->backup_left( $user->ID ), $this->devices_count( $user->ID ) ) ) . '</p>';
			}else{
				$out .= '<p>' . esc_html__( 'Off.', 'pie-register' ) . ( $this->required_for( $user ) ? ' ' . esc_html__( 'Required for this user\'s role; they will be asked to set it up when they log in.', 'pie-register' ) : '' ) . '</p>';
			}
			if( $methods || $this->backup_left( $user->ID ) || $this->devices_count( $user->ID ) ){
				$out .= '<p><button type="button" class="button piereg-2fa-act" data-op="admin_reset" data-confirm="reset">' . esc_html__( 'Reset two-step verification', 'pie-register' ) . '</button></p>';
				$out .= '<p class="description">' . esc_html__( 'Use this when the user has lost their phone and backup codes. They can log in with only their password until they set it up again.', 'pie-register' ) . '</p>';
			}
			return $out . '</div>';
		}

		/*
			* The user's own section. $state shows a step in progress: totp (secret), email (code sent), codes (new backup codes),
			* plus an optional message.
		*/
		function profile_html( $user, $state = array() ){
			$o		 = $this->get_options();
			$methods = $this->user_methods( $user->ID );
			$out	 = '<div class="piereg-2fa-profile" id="piereg-2fa-profile">';
			$out	.= '<h3 class="piereg-2fa-title">' . esc_html__( 'Two-step verification', 'pie-register' ) . '</h3>';
			$msg	 = isset( $state['message'] ) ? $state['message'] : array();
			$out	.= '<div class="piereg-2fa-msg" aria-live="polite">' . ( $msg ? '<p class="' . esc_attr( $msg[0] === 'success' ? 'piereg_message' : 'piereg_login_error' ) . '">' . esc_html( $msg[1] ) . '</p>' : '' ) . '</div>';
			$out	.= '<p>' . esc_html__( 'Protect your account with a second step at login: after your password, enter a code from your phone or e-mail.', 'pie-register' ) . '</p>';
			if( ! $methods && $this->required_for( $user ) ){
				$left = $this->grace_left( $user );
				/* translators: %d: logins left */
				$out .= '<p class="piereg-2fa-required">' . esc_html( $left > 0 ? sprintf( _n( 'Two-step verification is required for your account. Please set it up now; you can log in %d more time without it.', 'Two-step verification is required for your account. Please set it up now; you can log in %d more times without it.', $left, 'pie-register' ), $left ) : __( 'Two-step verification is required for your account. You will be asked to set it up at your next login.', 'pie-register' ) ) . '</p>';
			}

			// Authenticator app
			if( in_array( 'totp', $o['methods'], true ) ){
				$out .= '<div class="piereg-2fa-method"><h4>' . esc_html__( 'Authenticator app', 'pie-register' ) . '</h4>';
				if( in_array( 'totp', $methods, true ) ){
					$t = get_user_meta( $user->ID, self::M_TOTP, true );
					/* translators: %s: date */
					$out .= '<p class="piereg-2fa-on">' . esc_html( sprintf( __( 'On since %s.', 'pie-register' ), date_i18n( get_option( 'date_format' ), (int) $t['added'] ) ) ) . '</p>';
					$out .= '<button type="button" class="button piereg-2fa-act" data-op="totp_off" data-confirm="off">' . esc_html__( 'Turn off', 'pie-register' ) . '</button>';
				}elseif( ! empty( $state['totp'] ) ){
					$out .= $this->totp_setup_html( $state['totp'], $user );
					$out .= '<div class="piereg-2fa-confirm">' . $this->profile_code_input() . '<button type="button" class="button button-primary piereg-2fa-act" data-op="totp_confirm" data-code="1">' . esc_html__( 'Turn on', 'pie-register' ) . '</button> <button type="button" class="button-link piereg-2fa-act" data-op="cancel">' . esc_html__( 'Cancel', 'pie-register' ) . '</button></div>';
				}else{
					$out .= '<p>' . esc_html__( 'Get codes from an app on your phone. Works without signal.', 'pie-register' ) . '</p>';
					$out .= '<button type="button" class="button piereg-2fa-act" data-op="totp_start">' . esc_html__( 'Set up', 'pie-register' ) . '</button>';
				}
				$out .= '</div>';
			}

			// E-mail codes
			if( in_array( 'email', $o['methods'], true ) ){
				$out .= '<div class="piereg-2fa-method"><h4>' . esc_html__( 'E-mail codes', 'pie-register' ) . '</h4>';
				if( in_array( 'email', $methods, true ) ){
					/* translators: %s: masked e-mail address */
					$out .= '<p class="piereg-2fa-on">' . esc_html( sprintf( __( 'On. Codes go to %s.', 'pie-register' ), $this->mask_email( $user->user_email ) ) ) . '</p>';
					$out .= '<button type="button" class="button piereg-2fa-act" data-op="email_off" data-confirm="off">' . esc_html__( 'Turn off', 'pie-register' ) . '</button>';
				}elseif( ! empty( $state['email'] ) ){
					/* translators: %s: masked e-mail address */
					$out .= '<p>' . esc_html( sprintf( __( 'We sent a 6-digit code to %s. Enter it to confirm.', 'pie-register' ), $this->mask_email( $user->user_email ) ) ) . '</p>';
					$out .= '<div class="piereg-2fa-confirm">' . $this->profile_code_input() . '<button type="button" class="button button-primary piereg-2fa-act" data-op="email_confirm" data-code="1">' . esc_html__( 'Turn on', 'pie-register' ) . '</button> <button type="button" class="button-link piereg-2fa-act" data-op="cancel">' . esc_html__( 'Cancel', 'pie-register' ) . '</button></div>';
				}else{
					/* translators: %s: masked e-mail address */
					$out .= '<p>' . esc_html( sprintf( __( 'Get a code by e-mail at %s each time you log in.', 'pie-register' ), $this->mask_email( $user->user_email ) ) ) . '</p>';
					$out .= '<button type="button" class="button piereg-2fa-act" data-op="email_start">' . esc_html__( 'Set up', 'pie-register' ) . '</button>';
				}
				$out .= '</div>';
			}

			// Backup codes and devices, once a method is on
			if( $methods ){
				$out .= '<div class="piereg-2fa-method"><h4>' . esc_html__( 'Backup codes', 'pie-register' ) . '</h4>';
				if( ! empty( $state['codes'] ) ){
					$out .= '<p>' . esc_html__( 'Save these codes somewhere safe. Each one works once, if you cannot use your usual method. They are shown only now.', 'pie-register' ) . '</p>' . $this->codes_list( $state['codes'] );
				}else{
					$left = $this->backup_left( $user->ID );
					/* translators: %d: number of codes */
					$out .= '<p' . ( $left <= 2 ? ' class="piereg-2fa-warn"' : '' ) . '>' . esc_html( sprintf( _n( '%d code left.', '%d codes left.', $left, 'pie-register' ), $left ) ) . '</p>';
				}
				$out .= '<button type="button" class="button piereg-2fa-act" data-op="codes_new"' . ( $this->backup_left( $user->ID ) ? ' data-confirm="codes"' : '' ) . '>' . esc_html__( 'Make new codes', 'pie-register' ) . '</button></div>';

				if( (int) $o['remember_days'] > 0 ){
					$n = $this->devices_count( $user->ID );
					$out .= '<div class="piereg-2fa-method"><h4>' . esc_html__( 'Remembered devices', 'pie-register' ) . '</h4>';
					/* translators: %d: number of devices */
					$out .= '<p>' . esc_html( sprintf( _n( '%d device skips the second step.', '%d devices skip the second step.', $n, 'pie-register' ), $n ) ) . '</p>';
					if( $n ){
						$out .= '<button type="button" class="button piereg-2fa-act" data-op="devices_forget">' . esc_html__( 'Forget all devices', 'pie-register' ) . '</button>';
					}
					$out .= '</div>';
				}
			}
			return $out . '</div>';
		}

		function profile_code_input(){
			return '<input type="text" class="input_fields regular-text piereg-2fa-code" value="" autocomplete="one-time-code" inputmode="numeric" maxlength="6" placeholder="123456" aria-label="' . esc_attr__( 'Code', 'pie-register' ) . '" /> ';
		}

		function profile_setup( $user_id ){
			$s = get_user_meta( $user_id, self::M_SETUP, true );
			return is_array( $s ) ? $s : array();
		}

		function ajax_profile(){
			check_ajax_referer( 'piereg_2fa_profile', 'nonce' );
			$me = wp_get_current_user();
			$op = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
			if( ! $me->exists() ){
				wp_send_json_error( array( 'message' => __( 'Please log in again.', 'pie-register' ) ) );
			}

			if( $op === 'admin_reset' ){
				$uid = isset( $_POST['user'] ) ? absint( $_POST['user'] ) : 0;
				$target = get_userdata( $uid );
				if( ! $target || ! current_user_can( 'edit_user', $uid ) || ! current_user_can( 'edit_users' ) ){
					wp_send_json_error( array( 'message' => __( 'You are not allowed to do that.', 'pie-register' ) ) );
				}
				$this->reset_user( $uid );
				do_action( 'piereg_2fa_reset', $uid, $me->ID );
				wp_send_json_success( array( 'html' => $this->admin_view_html( $target ), 'message' => __( 'Two-step verification was reset for this user.', 'pie-register' ) ) );
			}

			if( ! $this->can_set_up() ){
				wp_send_json_error( array( 'message' => __( 'Two-step verification is not available.', 'pie-register' ) ) );
			}
			$uid	= $me->ID;
			$o		= $this->get_options();
			$code	= isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '';
			$setup	= $this->profile_setup( $uid );
			$state	= array();
			$had	= (bool) $this->user_methods( $uid );

			switch( $op ){
				case 'totp_start':
					if( in_array( 'totp', $o['methods'], true ) ){
						$setup['totp'] = PieReg_TOTP::new_secret();
						$setup['totp_expires'] = time() + HOUR_IN_SECONDS;
						update_user_meta( $uid, self::M_SETUP, $setup );
						$state['totp'] = $setup['totp'];
					}
					break;

				case 'totp_confirm':
					if( empty( $setup['totp'] ) || (int) $setup['totp_expires'] < time() ){
						$state['message'] = array( 'error', __( 'The set-up expired. Please start again.', 'pie-register' ) );
						break;
					}
					if( $this->locked_for( $uid ) ){
						$state['totp'] = $setup['totp'];
						$state['message'] = array( 'error', __( 'Too many wrong codes. Please wait a few minutes.', 'pie-register' ) );
						break;
					}
					$step = PieReg_TOTP::verify( $setup['totp'], $code );
					if( $step === false ){
						$this->record_failure( $uid );
						$state['totp'] = $setup['totp'];
						$state['message'] = array( 'error', __( 'That code is not right. Check that the time on your phone is correct, then try the newest code.', 'pie-register' ) );
						break;
					}
					update_user_meta( $uid, self::M_TOTP, array( 'secret' => $this->encrypt( $setup['totp'] ), 'added' => time() ) );
					update_user_meta( $uid, self::M_TOTP_LAST, $step );
					unset( $setup['totp'], $setup['totp_expires'] );
					update_user_meta( $uid, self::M_SETUP, $setup );
					$state = $this->after_turning_on( $uid, $had, __( 'Authenticator app turned on.', 'pie-register' ) );
					break;

				case 'email_start':
					if( ! in_array( 'email', $o['methods'], true ) ){
						break;
					}
					if( ! empty( $setup['email_sent'] ) && time() - (int) $setup['email_sent'] < self::RESEND_WAIT ){
						$state['email'] = 1;
						/* translators: %d: seconds */
						$state['message'] = array( 'error', sprintf( __( 'Please wait %d seconds before asking for another code.', 'pie-register' ), self::RESEND_WAIT ) );
						break;
					}
					$c = $this->random_digits();
					$setup['email_hash']	= $this->hash_code( $c );
					$setup['email_expires']	= time() + self::CODE_TTL;
					$setup['email_sent']	= time();
					update_user_meta( $uid, self::M_SETUP, $setup );
					if( $this->send_code_mail( $me, $c, 'setup' ) ){
						$state['email'] = 1;
					}else{
						$state['message'] = array( 'error', __( 'The e-mail could not be sent. Check that this site can send e-mail.', 'pie-register' ) );
					}
					break;

				case 'email_confirm':
					if( $this->locked_for( $uid ) ){
						$state['email'] = 1;
						$state['message'] = array( 'error', __( 'Too many wrong codes. Please wait a few minutes.', 'pie-register' ) );
						break;
					}
					if( empty( $setup['email_hash'] ) || (int) $setup['email_expires'] < time() || ! hash_equals( $setup['email_hash'], $this->hash_code( $code ) ) ){
						$this->record_failure( $uid );
						$state['email'] = ! empty( $setup['email_hash'] );
						$state['message'] = array( 'error', __( 'That code is not right, or it expired.', 'pie-register' ) );
						break;
					}
					update_user_meta( $uid, self::M_EMAIL, time() );
					unset( $setup['email_hash'], $setup['email_expires'], $setup['email_sent'] );
					update_user_meta( $uid, self::M_SETUP, $setup );
					$state = $this->after_turning_on( $uid, $had, __( 'E-mail codes turned on.', 'pie-register' ) );
					break;

				case 'totp_off':
				case 'email_off':
					$which = $op === 'totp_off' ? 'totp' : 'email';
					if( $this->required_for( $me ) && $this->user_methods( $uid ) === array( $which ) ){
						$state['message'] = array( 'error', __( 'Two-step verification is required for your account. Turn on the other method first.', 'pie-register' ) );
						break;
					}
					if( $which === 'totp' ){
						delete_user_meta( $uid, self::M_TOTP );
						delete_user_meta( $uid, self::M_TOTP_LAST );
					}else{
						delete_user_meta( $uid, self::M_EMAIL );
					}
					if( ! $this->user_methods( $uid ) ){
						delete_user_meta( $uid, self::M_BACKUP );
						delete_user_meta( $uid, self::M_DEVICES );
					}
					$state['message'] = array( 'success', __( 'Turned off.', 'pie-register' ) );
					break;

				case 'codes_new':
					if( $had ){
						$state['codes'] = $this->new_backup_codes( $uid );
						$state['message'] = array( 'success', __( 'New backup codes made. Your old codes no longer work.', 'pie-register' ) );
					}
					break;

				case 'devices_forget':
					delete_user_meta( $uid, self::M_DEVICES );
					$state['message'] = array( 'success', __( 'All devices will be asked for a code at the next login.', 'pie-register' ) );
					break;

				case 'cancel':
					delete_user_meta( $uid, self::M_SETUP );
					break;
			}
			wp_send_json_success( array( 'html' => $this->profile_html( get_userdata( $uid ), $state ) ) );
		}

		/* After the first method is turned on, make backup codes straight away */
		function after_turning_on( $uid, $had, $text ){
			$state = array( 'message' => array( 'success', $text ) );
			if( ! $had || ! $this->backup_left( $uid ) ){
				$state['codes'] = $this->new_backup_codes( $uid );
			}
			delete_user_meta( $uid, self::M_GRACE );
			$this->revoke_api_key( $uid );
			return $state;
		}

		function reset_user( $uid ){
			foreach( array( self::M_TOTP, self::M_TOTP_LAST, self::M_EMAIL, self::M_BACKUP, self::M_DEVICES, self::M_GRACE, self::M_FAIL, self::M_SETUP ) as $key ){
				delete_user_meta( $uid, $key );
			}
			$this->revoke_api_key( $uid );
		}

		/* Reminder in wp-admin while two-step verification is required but not set up */
		function grace_notice(){
			$user = wp_get_current_user();
			if( ! $user->exists() || ! $this->can_set_up() || ! $this->required_for( $user ) || $this->user_methods( $user->ID ) ){
				return;
			}
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if( $screen && $screen->id === 'profile' ){
				return;
			}
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Two-step verification is required for your account.', 'pie-register' ) . ' <a href="' . esc_url( admin_url( 'profile.php#piereg-2fa-profile' ) ) . '">' . esc_html__( 'Set it up now', 'pie-register' ) . '</a></p></div>';
		}

		/* ------------------------------------------------------------------
			* E-mail template (Email Notifications > User Notification)
		------------------------------------------------------------------ */
		function type_label(){
			return __( 'Two-step verification code (sent at login when the e-mail code method is used; always sent, even if turned off here).', 'pie-register' );
		}

		function add_email_type( $types ){
			if( ! is_array( $types ) || ! did_action( 'init' ) ){
				return $types;
			}
			if( ! isset( $types[ self::MAIL_TYPE ] ) ){
				$types[ self::MAIL_TYPE ] = $this->type_label();
			}
			return $types;
		}

		function email_defaults(){
			$t = self::MAIL_TYPE;
			/* translators: %blogname% is a replacement key, keep it exactly as it is */
			$subject = __( 'Your login code for %blogname%', 'pie-register' );
			/* translators: %user_login% is a replacement key, keep it exactly as it is */
			$hello = __( 'Hi %user_login%,', 'pie-register' );
			/* translators: %code_expiry_minutes% and %blogname% are replacement keys, keep them exactly as they are */
			$expiry = __( 'It works for %code_expiry_minutes% minutes. If you did not just try to log in to %blogname%, change your password straight away.', 'pie-register' ); // phpcs:ignore WordPress.WP.I18n.UnorderedPlaceholdersText -- named replacement keys filled in with str_replace(), not printf() placeholders
			return array(
				'user_enable_' . $t			=> 1,
				'user_from_name_' . $t		=> get_option( 'blogname' ),
				'user_from_email_' . $t		=> get_option( 'admin_email' ),
				'user_to_email_' . $t		=> get_option( 'admin_email' ),
				'user_subject_email_' . $t	=> $subject,
				'user_formate_email_' . $t	=> '1',
				'user_message_email_' . $t	=> '<p>' . $hello . '</p><p>' . __( 'Your login code is:', 'pie-register' ) . '</p><p style="font-size:26px;letter-spacing:6px;"><strong>%two_factor_code%</strong></p><p>' . $expiry . '</p>',
			);
		}

		function add_email_defaults( $value ){
			// The main option is read very early; translations are only allowed from "init" on
			if( ! is_array( $value ) || ! did_action( 'init' ) ){
				return $value;
			}
			$defaults = $this->email_defaults();
			foreach( $defaults as $k => $v ){
				if( ! isset( $value[ $k ] ) ){
					$value[ $k ] = $v;
				}
			}
			// "Reset to default settings" saves each e-mail type's description as its subject; use the real default subject instead
			$k = 'user_subject_email_' . self::MAIL_TYPE;
			if( $value[ $k ] === $this->type_label() ){
				$value[ $k ] = $defaults[ $k ];
			}
			return $value;
		}

		function set_html_type(){
			return 'text/html';
		}

		/*
			* $purpose "login": the login code (editable template). "setup": confirming the address when a logged-in user turns on
			* e-mail codes on their profile, with its own wording so it does not read like someone is logging in.
		*/
		function send_code_mail( $user, $code, $purpose = 'login' ){
			if( ! ( $user instanceof WP_User ) || ! is_email( $user->user_email ) ){
				return false;
			}
			$t		= self::MAIL_TYPE;
			$o		= get_option( OPTION_PIE_REGISTER );
			$o		= is_array( $o ) ? array_merge( $this->email_defaults(), $o ) : $this->email_defaults();
			if( $purpose === 'setup' ){
				/* translators: %blogname% is a replacement key, keep it exactly as it is */
				$o[ 'user_subject_email_' . $t ]	= __( 'Confirm e-mail login codes for %blogname%', 'pie-register' );
				/* translators: %user_login% is a replacement key, keep it exactly as it is */
				$hello	= __( 'Hi %user_login%,', 'pie-register' );
				/* translators: %blogname% is a replacement key, keep it exactly as it is */
				$intro	= __( 'You asked to get your login codes for %blogname% by e-mail. To turn this on, enter this code on your profile page:', 'pie-register' );
				/* translators: %code_expiry_minutes% is a replacement key, keep it exactly as it is */
				$expiry	= __( 'It works for %code_expiry_minutes% minutes. If you did not ask for this, you can ignore this e-mail; nothing changes.', 'pie-register' );
				$o[ 'user_formate_email_' . $t ]	= '1';
				$o[ 'user_message_email_' . $t ]	= '<p>' . $hello . '</p><p>' . $intro . '</p><p style="font-size:26px;letter-spacing:6px;"><strong>%two_factor_code%</strong></p><p>' . $expiry . '</p>';
			}
			$vars	= array(
				'%user_login%'			=> $user->user_login,
				'%user_email%'			=> $user->user_email,
				'%display_name%'		=> $user->display_name,
				'%firstname%'			=> (string) get_user_meta( $user->ID, 'first_name', true ),
				'%lastname%'			=> (string) get_user_meta( $user->ID, 'last_name', true ),
				'%blogname%'			=> wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES ),
				'%siteurl%'				=> home_url( '/' ),
				'%two_factor_code%'		=> $code,
				'%code_expiry_minutes%'	=> (string) ( self::CODE_TTL / 60 ),
			);
			$subject = str_replace( array_keys( $vars ), array_values( $vars ), html_entity_decode( (string) $o[ 'user_subject_email_' . $t ], ENT_COMPAT, 'UTF-8' ) );
			$message = (string) $o[ 'user_message_email_' . $t ];
			if( (string) $o[ 'user_formate_email_' . $t ] === '0' ){
				$message = nl2br( wp_strip_all_tags( $message ) );
			}
			$body_vars = array_map( 'esc_html', $vars );
			$body_vars['%siteurl%'] = esc_url( $vars['%siteurl%'] );
			// The code must always reach the user, even if the template lost the placeholder
			if( strpos( $message, '%two_factor_code%' ) === false ){
				$message .= '<p><strong>%two_factor_code%</strong></p>';
			}
			$message	= apply_filters( 'piereg_email_body', str_replace( array_keys( $body_vars ), array_values( $body_vars ), $message ), $user );
			$from_name	= html_entity_decode( (string) $o[ 'user_from_name_' . $t ], ENT_COMPAT, 'UTF-8' );
			$from_email	= sanitize_email( (string) $o[ 'user_from_email_' . $t ] );
			$reply		= sanitize_email( (string) $o[ 'user_to_email_' . $t ] );
			$headers	= array();
			if( $from_email ){ $headers[] = 'From: ' . $from_name . ' <' . $from_email . '>'; }
			if( $reply ){ $headers[] = 'Reply-To: ' . $reply; }
			add_filter( 'wp_mail_content_type', array( $this, 'set_html_type' ) );
			$sent = wp_mail( $user->user_email, $subject, $message, $headers );
			remove_filter( 'wp_mail_content_type', array( $this, 'set_html_type' ) );
			return $sent;
		}

		/* ------------------------------------------------------------------
			* Settings > Security > Two-Factor
		------------------------------------------------------------------ */
		function render_settings(){
			wp_enqueue_style( 'piereg_2fa', PIEREG_PLUGIN_URL . 'assets/css/piereg_2fa.css', array(), $this->asset_version() );
			$o		 = $this->get_options();
			$pro	 = $this->is_pro();
			$users	 = count( get_users( array( 'fields' => 'ID', 'number' => -1, 'meta_query' => array( 'relation' => 'OR', array( 'key' => self::M_TOTP, 'compare' => 'EXISTS' ), array( 'key' => self::M_EMAIL, 'compare' => 'EXISTS' ) ) ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- settings screen only
			if( $this->settings_notice ){
				echo '<div class="' . esc_attr( $this->settings_notice[0] === 'success' ? 'updated' : 'error' ) . ' fade msg_belowheading"><p><strong>' . esc_html( $this->settings_notice[1] ) . '</strong></p></div>';
			}
			?>
			<form action="" method="post" id="frm_settings_two_factor" class="piereg-2fa-settings">
				<?php wp_nonce_field( 'piereg_2fa_settings', 'piereg_2fa_settings_nonce' ); ?>
				<h3><?php esc_html_e( 'Two-step verification (two-factor authentication)', 'pie-register' ); ?></h3>
				<p class="description"><?php esc_html_e( 'After the password, users enter a code from an authenticator app or from an e-mail. Users turn it on for themselves on their profile page; you can require it for some roles.', 'pie-register' ); ?></p>
				<div class="fields">
					<label for="piereg_2fa_enable"><?php esc_html_e( 'Two-step verification', 'pie-register' ); ?></label>
					<select class="input_fields" id="piereg_2fa_enable" name="piereg_2fa[enable]" <?php disabled( ! $pro ); ?>>
						<option value="0" <?php selected( empty( $o['enable'] ) ); ?>><?php esc_html_e( 'Off', 'pie-register' ); ?></option>
						<option value="1" <?php selected( ! empty( $o['enable'] ) ); ?>><?php esc_html_e( 'On', 'pie-register' ); ?></option>
					</select>
				</div>
				<div class="fields">
					<label><?php esc_html_e( 'Methods users can choose', 'pie-register' ); ?></label>
					<div class="piereg-2fa-checks">
						<label><input type="checkbox" name="piereg_2fa[methods][]" value="totp" <?php checked( in_array( 'totp', $o['methods'], true ) ); ?> <?php disabled( ! $pro ); ?> /> <?php esc_html_e( 'Authenticator app (Google Authenticator, Microsoft Authenticator, Authy, 1Password…)', 'pie-register' ); ?></label>
						<label><input type="checkbox" name="piereg_2fa[methods][]" value="email" <?php checked( in_array( 'email', $o['methods'], true ) ); ?> <?php disabled( ! $pro ); ?> /> <?php esc_html_e( 'Code sent by e-mail', 'pie-register' ); ?></label>
					</div>
				</div>
				<div class="fields">
					<label><?php esc_html_e( 'Required for these roles', 'pie-register' ); ?></label>
					<div class="piereg-2fa-checks">
						<?php foreach( wp_roles()->get_names() as $role => $name ) : ?>
							<label><input type="checkbox" name="piereg_2fa[roles][]" value="<?php echo esc_attr( $role ); ?>" <?php checked( in_array( $role, $o['roles'], true ) ); ?> <?php disabled( ! $pro ); ?> /> <?php echo esc_html( translate_user_role( $name ) ); ?></label>
						<?php endforeach; ?>
						<span class="piereg-2fa-hint"><?php esc_html_e( 'Ticked roles must use it. Users in other roles can still turn it on for themselves on their profile.', 'pie-register' ); ?></span>
					</div>
				</div>
				<div class="fields">
					<label for="piereg_2fa_grace"><?php esc_html_e( 'Logins allowed before set-up is forced', 'pie-register' ); ?></label>
					<input type="number" min="0" max="20" class="input_fields" id="piereg_2fa_grace" name="piereg_2fa[grace_logins]" value="<?php echo esc_attr( (int) $o['grace_logins'] ); ?>" <?php disabled( ! $pro ); ?> />
				</div>
				<div class="fields">
					<label for="piereg_2fa_remember_days"><?php esc_html_e( '"Do not ask again on this device" for (days, 0 = off)', 'pie-register' ); ?></label>
					<input type="number" min="0" max="365" class="input_fields" id="piereg_2fa_remember_days" name="piereg_2fa[remember_days]" value="<?php echo esc_attr( (int) $o['remember_days'] ); ?>" <?php disabled( ! $pro ); ?> />
				</div>
				<div class="fields">
					<label for="piereg_2fa_app_passwords"><?php esc_html_e( 'Application passwords (REST API, XML-RPC)', 'pie-register' ); ?></label>
					<select class="input_fields" id="piereg_2fa_app_passwords" name="piereg_2fa[app_passwords]" <?php disabled( ! $pro ); ?>>
						<option value="1" <?php selected( ! empty( $o['app_passwords'] ) ); ?>><?php esc_html_e( 'Allowed for accounts with two-step verification', 'pie-register' ); ?></option>
						<option value="0" <?php selected( empty( $o['app_passwords'] ) ); ?>><?php esc_html_e( 'Not allowed for accounts with two-step verification', 'pie-register' ); ?></option>
					</select>
				</div>
				<p class="description">
					<?php /* translators: %s: number of users */ ?>
					<?php echo esc_html( sprintf( _n( '%s user has two-step verification turned on.', '%s users have two-step verification turned on.', $users, 'pie-register' ), number_format_i18n( $users ) ) ); ?><br />
					<?php esc_html_e( 'Users set it up on their profile: the Pie Register profile page, the [pie_register_2fa] shortcode, or wp-admin > Profile. If someone loses their phone and backup codes, open their profile in wp-admin > Users and click "Reset two-step verification". The login code e-mail can be edited under Email Notifications > User Notification.', 'pie-register' ); ?><br />
					<?php esc_html_e( 'Locked out yourself? Add define( \'PIEREG_DISABLE_2FA\', true ); to wp-config.php, log in, fix it, then remove the line.', 'pie-register' ); ?>
				</p>
				<div class="fields fields_submitbtn"><input type="submit" class="submit_btn" value="<?php esc_attr_e( 'Save Settings', 'pie-register' ); ?>" <?php disabled( ! $pro ); ?> /></div>
			</form>
			<?php
		}

		function save_settings(){
			if( ! isset( $_POST['piereg_2fa_settings_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['piereg_2fa_settings_nonce'] ) ), 'piereg_2fa_settings' ) ){
				return;
			}
			if( ! current_user_can( 'piereg_manage_cap' ) || ! $this->is_pro() ){
				return;
			}
			$in		= ( isset( $_POST['piereg_2fa'] ) && is_array( $_POST['piereg_2fa'] ) ) ? wp_unslash( $_POST['piereg_2fa'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each value is checked below
			$roles	= array_keys( wp_roles()->get_names() );
			$out	= array(
				'enable'		=> ! empty( $in['enable'] ) ? 1 : 0,
				'methods'		=> array_values( array_intersect( array( 'totp', 'email' ), isset( $in['methods'] ) ? array_map( 'sanitize_key', (array) $in['methods'] ) : array() ) ),
				'roles'			=> array_values( array_intersect( $roles, isset( $in['roles'] ) ? array_map( 'sanitize_key', (array) $in['roles'] ) : array() ) ),
				'grace_logins'	=> isset( $in['grace_logins'] ) ? min( 20, absint( $in['grace_logins'] ) ) : 3,
				'remember_days'	=> isset( $in['remember_days'] ) ? min( 365, absint( $in['remember_days'] ) ) : 30,
				'app_passwords'	=> ! empty( $in['app_passwords'] ) ? 1 : 0,
			);
			if( ! $out['methods'] ){
				$out['methods'] = array( 'totp' );
				$this->settings_notice = array( 'error', __( 'At least one method is needed, so the authenticator app was kept on. Other settings were saved.', 'pie-register' ) );
			}else{
				$this->settings_notice = array( 'success', __( 'Settings saved.', 'pie-register' ) );
			}
			// Say so when a number was above its maximum (the browser limits can be bypassed)
			if( ( isset( $in['grace_logins'] ) && absint( $in['grace_logins'] ) > 20 ) || ( isset( $in['remember_days'] ) && absint( $in['remember_days'] ) > 365 ) ){
				$this->settings_notice[1] .= ' ' . __( 'Values above the maximum were saved as the maximum (20 logins, 365 days).', 'pie-register' );
			}
			update_option( self::OPTION, $out );
		}

		function uninstall(){
			delete_option( self::OPTION );
			foreach( array( self::M_TOTP, self::M_TOTP_LAST, self::M_EMAIL, self::M_BACKUP, self::M_DEVICES, self::M_GRACE, self::M_FAIL, self::M_SETUP ) as $key ){
				delete_metadata( 'user', 0, $key, '', true );
			}
		}
	}
	$GLOBALS['piereg_two_factor'] = new PieReg_Two_Factor();
}
