<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

/**
 * Helpers for the Blink repeat payment schedule feature.
 *
 * When repeat payments are enabled, the schedule is created at checkout from the
 * live payment intent and card token (not from a stored transaction). The actual
 * API call and 3DS handling live in Blink_Payment_Handler::blink_process_repeat_payment(),
 * which mirrors the standard card flow; this class only holds the gating and
 * response-parsing helpers.
 *
 * @see https://api-docs.blinkpayment.co.uk/apidocs/create-repeat-payment
 */
class Blink_Repeat_Handler {

	/**
	 * @var Blink_Payment_Gateway
	 */
	private $gateway;

	public function __construct( $gateway ) {
		$this->gateway = $gateway;
	}

	/**
	 * Whether a checkout request should be processed as a repeat payment schedule.
	 *
	 * Repeat schedules are created from a new card via the payment page ( ccElement
	 * -> paymentToken ), so this only applies to the credit-card method. Preauth and
	 * recurring schedules are mutually exclusive.
	 *
	 * @param array $request The checkout request ( $_POST ).
	 * @return bool
	 */
	public function blink_applies_to_request( $request ) {
		if ( ! $this->gateway->repeat_payments_enabled ) {
			return false;
		}
		if ( $this->gateway->preauthorize_payments ) {
			return false;
		}
		$method = isset( $request['payment_by'] ) ? $request['payment_by'] : '';
		return 'credit-card' === $method;
	}

	/**
	 * Pull the schedule identifier out of the (loosely documented) API response.
	 * MOTO responses return the schedule data directly; ECOM responses return an
	 * acsform and deliver the id on the return URL after 3DS.
	 *
	 * @param mixed $api_body Decoded response body.
	 * @return string
	 */
	public function blink_extract_schedule_id( $api_body ) {
		if ( ! is_array( $api_body ) ) {
			return '';
		}

		$candidates = array( 'repeat_schedule_id', 'schedule_id', 'id', 'repeat_id' );

		// Some Blink endpoints wrap the payload in a `data` envelope.
		$sources = array( $api_body );
		if ( ! empty( $api_body['data'] ) && is_array( $api_body['data'] ) ) {
			$sources[] = $api_body['data'];
		}

		foreach ( $sources as $source ) {
			foreach ( $candidates as $key ) {
				if ( ! empty( $source[ $key ] ) ) {
					return sanitize_text_field( (string) $source[ $key ] );
				}
			}
		}

		return '';
	}
}
