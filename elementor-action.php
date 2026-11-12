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
		$widget->end_controls_section();
	}

	public function run( $record, $ajax_handler ) {
		$b     = $record->get( 'form_settings' );
		$mezok = $record->get( 'fields' );
		$hj    = trim( $b['kreativmail_hozzajarulas'] ?? '' );
		if ( '' !== $hj && empty( $mezok[ $hj ]['raw_value'] ) ) {
			return;
		}
		kmforms_feliratkoztat(
			$b['kreativmail_lista'] ?? '',
			$mezok[ trim( $b['kreativmail_email'] ?? 'email' ) ]['value'] ?? '',
			$mezok[ trim( $b['kreativmail_nev'] ?? 'name' ) ]['value'] ?? '',
			$b['kreativmail_cimke'] ?? '',
			'Elementor: ' . ( $b['form_name'] ?? '' )
		);
	}

	public function on_export( $element ) {
		return $element;
	}
}
