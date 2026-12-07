<?php
defined( 'ABSPATH' ) || exit;

use Elementor\Controls_Manager;
use ElementorPro\Modules\Forms\Classes\Action_Base;

class KMForms_Elementor_Action extends Action_Base {

	public function get_name() {
		return 'kreativmail';
	}

	public function get_label() {
		return 'Kreatív Mail';
	}

	public function register_settings_section( $widget ) {
		$listak = get_option( 'kmforms_listak', [] );
		$widget->start_controls_section( 'section_kreativmail', [
			'label'     => 'Kreatív Mail',
			'condition' => [ 'submit_actions' => $this->get_name() ],
		] );
		$widget->add_control( 'kreativmail_lista', [
			'label'       => __( 'List', 'kreativmail-forms' ),
			'type'        => Controls_Manager::SELECT,
			'options'     => [ '' => __( '— select —', 'kreativmail-forms' ) ] + ( is_array( $listak ) ? $listak : [] ),
			'description' => $listak ? '' : __( 'Enter your API token first: Settings → Kreatív Mail.', 'kreativmail-forms' ),
		] );
		$widget->add_control( 'kreativmail_email', [
			'label'       => __( 'Email field ID', 'kreativmail-forms' ),
			'type'        => Controls_Manager::TEXT,
			'default'     => 'email',
			'description' => __( 'The ID shown on the field’s Advanced tab.', 'kreativmail-forms' ),
		] );
		$widget->add_control( 'kreativmail_nev', [
			'label'   => __( 'Name field ID', 'kreativmail-forms' ),
			'type'    => Controls_Manager::TEXT,
			'default' => 'name',
		] );
		$widget->add_control( 'kreativmail_hozzajarulas', [
			'label'       => __( 'Consent field ID', 'kreativmail-forms' ),
			'type'        => Controls_Manager::TEXT,
			'description' => __( 'If set, only visitors who ticked this checkbox are added to the list. If empty, every submitter is added (leave it empty only on newsletter signup forms).', 'kreativmail-forms' ),
		] );
		$widget->add_control( 'kreativmail_cimke', [
			'label'       => __( 'Tag', 'kreativmail-forms' ),
			'type'        => Controls_Manager::TEXT,
			'description' => __( 'Optional. You can start an automation on this tag.', 'kreativmail-forms' ),
		] );
		$widget->add_control( 'kreativmail_koszono_a', [
			'label'       => __( 'Thank-you page A (A/B test)', 'kreativmail-forms' ),
			'type'        => Controls_Manager::TEXT,
			'label_block' => true,
			'placeholder' => 'https://',
			'separator'   => 'before',
		] );
		$widget->add_control( 'kreativmail_koszono_b', [
			'label'       => __( 'Thank-you page B (A/B test)', 'kreativmail-forms' ),
			'type'        => Controls_Manager::TEXT,
			'label_block' => true,
			'placeholder' => 'https://',
			'description' => __( 'Fill in both to run an A/B test: submitters are sent to page A or B at random, half and half (the same email address always gets the same page), and subscribers get the koszono-a or koszono-b tag. This replaces the Redirect action’s address. Leave B empty to switch the test off.', 'kreativmail-forms' ),
		] );
		$widget->end_controls_section();
	}

	public function run( $record, $ajax_handler ) {
		$b     = $record->get( 'form_settings' );
		$mezok = $record->get( 'fields' );
		$email = $mezok[ trim( $b['kreativmail_email'] ?? 'email' ) ]['value'] ?? '';
		$cimke = [ $b['kreativmail_cimke'] ?? '' ];

		// A/B köszönőoldal: csak ha mindkét cím érvényes. A változat az e-mail címből jön, így ugyanaz a látogató mindig ugyanazt kapja.
		$oldal = [ 'a' => self::cim( $b['kreativmail_koszono_a'] ?? '' ), 'b' => self::cim( $b['kreativmail_koszono_b'] ?? '' ) ];
		if ( $oldal['a'] && $oldal['b'] ) {
			$valt            = crc32( strtolower( trim( (string) $email ) ) ) % 2 ? 'b' : 'a';
			$cimke[]         = 'koszono-' . $valt;
			self::$atiranyit = $oldal[ $valt ]; // a new_record horog teszi a válaszba, így a Redirect művelet sorrendjétől függetlenül ez nyer
		}

		$hj = trim( $b['kreativmail_hozzajarulas'] ?? '' );
		if ( '' !== $hj && empty( $mezok[ $hj ]['raw_value'] ) ) {
			return; // nem iratkozott fel, de az A/B átirányítás attól még megy
		}
		kmforms_feliratkoztat(
			$b['kreativmail_lista'] ?? '',
			$email,
			$mezok[ trim( $b['kreativmail_nev'] ?? 'name' ) ]['value'] ?? '',
			$cimke,
			'Elementor: ' . ( $b['form_name'] ?? '' )
		);
	}

	/** Az A/B-változat címe az aktuális beküldéshez; a new_record horog használat után üríti. */
	public static $atiranyit = '';

	/** Köszönőoldal-cím: http(s) hoszttal, vagy a webhelyen belüli útvonal (/koszonom/). Minden más: '' (nincs teszt). */
	private static function cim( $u ) {
		$u = esc_url_raw( trim( (string) $u ) );
		if ( 0 === strpos( $u, '/' ) && 0 !== strpos( $u, '//' ) ) {
			return $u;
		}
		return in_array( wp_parse_url( $u, PHP_URL_SCHEME ), [ 'http', 'https' ], true ) && wp_parse_url( $u, PHP_URL_HOST ) ? $u : '';
	}

	public function on_export( $element ) {
		return $element;
	}
}
