<?php
/**
 * Plugin Name: Kreatív Mail Forms
 * Description: Adds subscribers from Elementor Pro and Divi forms to your Kreatív Mail list. Elementor: Form → Actions After Submit → Kreatív Mail. Divi: a checkbox field with the ID “hirlevel”.
 * Version: 1.2.0
 * Author: Kreatívoldal
 * Author URI: https://kreativmail.hu/
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Text Domain: kreativmail-forms
 */

defined( 'ABSPATH' ) || exit;

// Törléskor a token se maradjon az adatbázisban.
register_uninstall_hook( __FILE__, 'kmforms_torles' );
function kmforms_torles() {
	foreach ( [ 'url', 'token', 'divi_lista', 'divi_cimke', 'listak', 'hiba' ] as $k ) {
		delete_option( 'kmforms_' . $k );
	}
}

function kmforms_opt( $k, $alap = '' ) {
	$v = get_option( 'kmforms_' . $k, '' );
	return '' === $v ? $alap : $v;
}

function kmforms_api( $method, $path, $body = null ) {
	if ( ! kmforms_opt( 'token' ) ) {
		throw new Exception( esc_html__( 'The API token is not set (Settings → Kreatív Mail).', 'kreativmail-forms' ) );
	}
	$res = wp_remote_request( 'https://app.kreativmail.hu/api/v1/' . $path, [
		'method'  => $method,
		'timeout' => 8, // a látogató a beküldésre vár
		'headers' => [ 'Authorization' => 'Bearer ' . kmforms_opt( 'token' ), 'Accept' => 'application/json' ],
		'body'    => $body,
	] );
	if ( is_wp_error( $res ) ) {
		throw new Exception( esc_html( $res->get_error_message() ) );
	}
	$kod = wp_remote_retrieve_response_code( $res );
	if ( $kod >= 300 && 409 !== $kod ) { // 409 = már feliratkozott, az nem hiba
		throw new Exception( esc_html( "$method $path: HTTP $kod " . mb_substr( wp_strip_all_tags( wp_remote_retrieve_body( $res ) ), 0, 300 ) ) );
	}
	$json = json_decode( wp_remote_retrieve_body( $res ), true );
	return is_array( $json ) ? $json : [];
}

/**
 * Feliratkoztat. Hibát nem dob tovább: a látogató űrlapja ettől még sikeres, a hiba a beállításoldalon és a PHP-naplóban látszik.
 * ponytail: szinkron hívás (max. ~3×8 mp a beküldésben, ha a Kreatív Mail lassú); háttérsor, ha ez a gyakorlatban zavar.
 */
function kmforms_feliratkoztat( $lista, $email, $nev, $cimke, $forras ) {
	$email = sanitize_email( $email );
	if ( ! is_email( $email ) ) {
		return; // elgépelt cím: a látogató hibája, nem beállítási hiba
	}
	try {
		if ( ! $lista ) {
			throw new Exception( esc_html__( 'No list selected.', 'kreativmail-forms' ) );
		}
		$id = null;
		// A cím a kérés törzsében megy, nem az URL-ben (így szerveroldali naplóba sem kerül).
		$talalatok = kmforms_api( 'POST', 'subscribers/lookup', [ 'email' => $email ] )['subscribers'] ?? [];
		if ( ! is_array( $talalatok ) ) {
			throw new Exception( esc_html__( 'Unexpected response from Kreatív Mail.', 'kreativmail-forms' ) );
		}
		foreach ( $talalatok as $s ) {
			if ( is_array( $s ) && isset( $s['id'] ) && ( $s['list_uid'] ?? '' ) === $lista ) {
				$id = $s['id'];
				if ( 'unsubscribed' === ( $s['status'] ?? '' ) ) { // most újra hozzájárult
					kmforms_api( 'PATCH', 'lists/' . rawurlencode( $lista ) . '/subscribers/' . rawurlencode( (string) $id ) . '/subscribe' );
				}
			}
		}
		if ( ! $id ) {
			// Magyar oldalon „Kovács Anna” → vezetéknév az első szó; máshol „Anna Kovács” → keresztnév az első. Egy szónál az a keresztnév.
			$reszek = preg_split( '/\s+/', trim( sanitize_text_field( $nev ) ), 2 );
			$magyar = 0 === strpos( get_locale(), 'hu' );
			$elso   = $reszek[0];
			$tobbi  = $reszek[1] ?? '';
			$id     = kmforms_api( 'POST', 'subscribers', [
				'list_uid'   => $lista,
				'EMAIL'      => $email,
				'FIRST_NAME' => ( $magyar && '' !== $tobbi ) ? $tobbi : $elso,
				'LAST_NAME'  => '' === $tobbi ? '' : ( $magyar ? $elso : $tobbi ),
			] )['subscriber_id'] ?? null;
		}
		if ( ! $id ) { // 2xx, de nincs azonosító: ne higgyük sikernek
			throw new Exception( esc_html__( 'Unexpected response from Kreatív Mail.', 'kreativmail-forms' ) );
		}
		$cimke_hiba = null;
		foreach ( (array) $cimke as $c ) { // egy címke (szöveg) vagy több (tömb, pl. A/B-teszt); az egyik hibája ne vigye el a többit
			if ( '' !== trim( (string) $c ) ) {
				try {
					kmforms_api( 'POST', 'subscribers/' . rawurlencode( (string) $id ) . '/add-tag', [ 'tag' => trim( (string) $c ) ] );
				} catch ( Throwable $e ) {
					$cimke_hiba = $e;
				}
			}
		}
		if ( $cimke_hiba ) {
			throw $cimke_hiba;
		}
		delete_option( 'kmforms_hiba' ); // a beállításoldal csak a még fennálló hibát mutassa
	} catch ( Throwable $e ) { // váratlan válaszalaknál a TypeError se döntse el a látogató beküldését
		update_option( 'kmforms_hiba', current_time( 'Y-m-d H:i' ) . " ($forras): " . $e->getMessage(), false );
		error_log( 'Kreatív Mail Forms (' . $forras . '): ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
	}
}

// --- Beállítások → Kreatív Mail ---

add_action( 'admin_init', function () {
	foreach ( [ 'token', 'divi_lista', 'divi_cimke' ] as $k ) {
		register_setting( 'kmforms', 'kmforms_' . $k, [ 'sanitize_callback' => 'sanitize_text_field' ] );
	}
} );

add_action( 'admin_menu', function () {
	add_options_page( 'Kreatív Mail', 'Kreatív Mail', 'manage_options', 'kmforms', 'kmforms_oldal' );
} );

add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), function ( $l ) {
	array_unshift( $l, '<a href="' . esc_url( admin_url( 'options-general.php?page=kmforms' ) ) . '">' . esc_html__( 'Settings', 'kreativmail-forms' ) . '</a>' );
	return $l;
} );

function kmforms_oldal() {
	// A listákat itt kérjük le és tároljuk: az Elementor-szerkesztő ebből tölti a listaválasztót, a látogatói oldal sosem hív API-t emiatt.
	$listak  = get_option( 'kmforms_listak', [] ); // API-hibánál is az utolsó ismert listák látszanak, így mentéskor nem vész el a választás
	$listak  = is_array( $listak ) ? $listak : [];
	$allapot = '';
	if ( kmforms_opt( 'token' ) ) {
		try {
			$friss = [];
			foreach ( kmforms_api( 'GET', 'lists?per_page=100' ) as $l ) {
				if ( ! isset( $l['uid'], $l['name'] ) ) {
					throw new Exception( esc_html__( 'Unexpected response from Kreatív Mail.', 'kreativmail-forms' ) );
				}
				$friss[ $l['uid'] ] = $l['name'];
			}
			$listak = $friss;
			update_option( 'kmforms_listak', $listak, false );
			/* translators: %d: number of lists */
			$allapot = '<span style="color:#008a20">✔ ' . esc_html( sprintf( __( 'Connection OK, lists: %d.', 'kreativmail-forms' ), count( $listak ) ) ) . '</span>';
		} catch ( Exception $e ) {
			$allapot = '<span style="color:#d63638">✖ ' . wp_kses( $e->getMessage(), [] ) . '</span>';
		}
	}
	$hiba = get_option( 'kmforms_hiba' );
	$jelol = [ 'b' => [], 'code' => [] ];
	?>
	<div class="wrap">
		<h1>Kreatív Mail</h1>
		<?php if ( $allapot ) : ?><p><?php echo wp_kses_post( $allapot ); ?></p><?php endif; ?>
		<?php if ( $hiba ) : ?><p><b><?php esc_html_e( 'Last error:', 'kreativmail-forms' ); ?></b> <?php echo wp_kses( $hiba, [] ); // a kivételüzenet már escapelt ?></p><?php endif; ?>
		<form method="post" action="options.php">
			<?php settings_fields( 'kmforms' ); ?>
			<table class="form-table" role="presentation">
				<tr><th><label for="kmforms_token"><?php esc_html_e( 'API token', 'kreativmail-forms' ); ?></label></th>
					<td><input type="password" class="regular-text" id="kmforms_token" name="kmforms_token" value="<?php echo esc_attr( kmforms_opt( 'token' ) ); ?>" autocomplete="off">
					<p class="description"><?php esc_html_e( 'In your Kreatív Mail account: click your name in the top right corner → WordPress plugins. The API token is shown there.', 'kreativmail-forms' ); ?></p></td></tr>
			</table>
			<h2>Elementor</h2>
			<p><?php echo wp_kses( __( 'In the form settings: <b>Actions After Submit</b> → add <b>Kreatív Mail</b>, then choose the list in the new “Kreatív Mail” section. After creating a new list, reload this page so that Elementor sees it too.', 'kreativmail-forms' ), $jelol ); ?></p>
			<h2>Divi</h2>
			<p><?php echo wp_kses( __( 'Add a <b>checkbox</b> field to your Divi form and set its Field ID to <code>hirlevel</code>. Everyone who ticks it is added to the list below. The email field ID must be <code>email</code> and the name field ID <code>name</code> (the Divi defaults).', 'kreativmail-forms' ), $jelol ); ?></p>
			<table class="form-table" role="presentation">
				<tr><th><label for="kmforms_divi_lista"><?php esc_html_e( 'List', 'kreativmail-forms' ); ?></label></th>
					<td><select id="kmforms_divi_lista" name="kmforms_divi_lista">
						<option value=""><?php esc_html_e( '— none (Divi disabled) —', 'kreativmail-forms' ); ?></option>
						<?php foreach ( $listak as $uid => $nev ) : ?>
							<option value="<?php echo esc_attr( $uid ); ?>" <?php selected( kmforms_opt( 'divi_lista' ), $uid ); ?>><?php echo esc_html( $nev ); ?></option>
						<?php endforeach; ?>
						<?php if ( kmforms_opt( 'divi_lista' ) && ! isset( $listak[ kmforms_opt( 'divi_lista' ) ] ) ) : ?>
							<?php /* translators: %s: list ID */ ?>
							<option value="<?php echo esc_attr( kmforms_opt( 'divi_lista' ) ); ?>" selected><?php echo esc_html( sprintf( __( '(unknown list: %s)', 'kreativmail-forms' ), kmforms_opt( 'divi_lista' ) ) ); ?></option>
						<?php endif; ?>
					</select></td></tr>
				<tr><th><label for="kmforms_divi_cimke"><?php esc_html_e( 'Tag', 'kreativmail-forms' ); ?></label></th>
					<td><input type="text" class="regular-text" id="kmforms_divi_cimke" name="kmforms_divi_cimke" value="<?php echo esc_attr( kmforms_opt( 'divi_cimke' ) ); ?>" placeholder="<?php esc_attr_e( 'optional', 'kreativmail-forms' ); ?>">
					<p class="description"><?php esc_html_e( 'You can start an automation on this tag (“Tag added” trigger).', 'kreativmail-forms' ); ?></p></td></tr>
			</table>
			<?php submit_button(); ?>
		</form>
	</div>
	<?php
}

// --- Elementor Pro: „Kreatív Mail” beküldés utáni művelet ---

add_action( 'elementor_pro/forms/actions/register', function ( $registrar ) {
	require_once __DIR__ . '/elementor-action.php';
	$registrar->register( new KMForms_Elementor_Action() );
} );

// A/B köszönőoldal: az összes beküldés utáni művelet után írjuk a válaszba, így felülírja a Redirect műveletet.
add_action( 'elementor_pro/forms/new_record', function ( $record, $ajax_handler ) {
	if ( class_exists( 'KMForms_Elementor_Action', false ) && KMForms_Elementor_Action::$atiranyit ) {
		$ajax_handler->add_response_data( 'redirect_url', KMForms_Elementor_Action::$atiranyit );
		KMForms_Elementor_Action::$atiranyit = '';
	}
}, 99, 2 );

// --- Divi (4.13.1+): a „hirlevel” jelölőnégyzet bepipálásakor ---

add_action( 'et_pb_contact_form_submit', function ( $mezok, $hiba = false ) {
	if ( $hiba || empty( $mezok['hirlevel']['value'] ) || ! kmforms_opt( 'divi_lista' ) ) {
		return;
	}
	kmforms_feliratkoztat( kmforms_opt( 'divi_lista' ), $mezok['email']['value'] ?? '', $mezok['name']['value'] ?? '', kmforms_opt( 'divi_cimke' ), 'Divi' );
}, 10, 2 );
