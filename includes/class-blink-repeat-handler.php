<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

/**
 * Handles creation of Blink repeat payment schedules.
 *
 * When a customer completes a payment, this handler creates a fixed repeat
 * schedule against the completed transaction using the Blink repeat-payments
 * API ( POST /pay/v1/repeat-payments ). Because the schedule is created from an
 * existing transaction_id, no card token, 3DS or device data is required and the
 * request is sent as MOTO ( type = 2 ) by default so it can run unattended.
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
	 * Triggered on woocommerce_payment_complete. Creates a repeat schedule for the
	 * order if repeat payments are enabled and the order is eligible.
	 *
	 * @param int $order_id Order ID.
	 */
	public function blink_maybe_create_schedule( $order_id ) {
		if ( ! $this->gateway->repeat_payments_enabled ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		if ( ! $this->blink_is_eligible_for_schedule( $order ) ) {
			return;
		}

		$this->blink_create_schedule( $order );
	}

	/**
	 * Whether an order should have a repeat schedule created for it.
	 *
	 * @param WC_Order $order Order object.
	 * @return bool
	 */
	public function blink_is_eligible_for_schedule( $order ) {
		$order_id = $order->get_id();

		// Only Blink orders.
		if ( $order->get_payment_method() !== 'blink' ) {
			return false;
		}

		// Don't create a schedule more than once for the same order.
		if ( ! empty( $order->get_meta( '_blink_repeat_schedule_id', true ) ) ) {
			Blink_Logger::log( 'Repeat schedule skipped: already scheduled', array( 'order_id' => $order_id ) );
			return false;
		}
		if ( 'yes' === $order->get_meta( '_blink_repeat_attempted', true ) ) {
			Blink_Logger::log( 'Repeat schedule skipped: already attempted', array( 'order_id' => $order_id ) );
			return false;
		}

		// We need a transaction to build the schedule from.
		$transaction_id = $this->blink_get_transaction_id( $order );
		if ( empty( $transaction_id ) ) {
			Blink_Logger::log( 'Repeat schedule skipped: no transaction id', array( 'order_id' => $order_id ) );
			return false;
		}

		// Repeat payments run against a stored card. Skip non-card sources such as
		// Direct Debit, which use their own recurring mechanism.
		$source = strtolower( (string) $order->get_meta( 'payment_type', true ) );
		if ( false !== strpos( $source, 'direct debit' ) ) {
			Blink_Logger::log( 'Repeat schedule skipped: direct debit source', array( 'order_id' => $order_id ) );
			return false;
		}

		// Must have a recurring amount.
		if ( (float) $order->get_total() <= 0 ) {
			return false;
		}

		return true;
	}

	/**
	 * Resolve the transaction id to build the schedule from. Prefers the rerun
	 * (captured) transaction for preauth orders, then falls back to the standard
	 * Blink transaction reference.
	 *
	 * @param WC_Order $order Order object.
	 * @return string
	 */
	private function blink_get_transaction_id( $order ) {
		$transaction_id = $order->get_meta( 'blink_rerun_id', true );
		if ( empty( $transaction_id ) ) {
			$transaction_id = $order->get_meta( 'blink_res', true );
		}
		if ( empty( $transaction_id ) ) {
			$transaction_id = $order->get_transaction_id();
		}
		return $transaction_id;
	}

	/**
	 * Build the start date for the first recurring payment: one frequency interval
	 * after the initial payment, so the schedule runs alongside (not on top of) the
	 * order that was just paid.
	 *
	 * @param string $frequency days|weeks|months
	 * @param int    $duration  Frequency multiplier.
	 * @return string Date in Y-m-d format.
	 */
	private function blink_get_start_payment_date( $frequency, $duration ) {
		$base     = current_time( 'timestamp' );
		$duration = max( 1, (int) $duration );
		$start    = strtotime( '+' . $duration . ' ' . $frequency, $base );
		if ( false === $start ) {
			$start = strtotime( '+1 month', $base );
		}
		return gmdate( 'Y-m-d', $start );
	}

	/**
	 * Create the repeat schedule via the Blink API.
	 *
	 * @param WC_Order $order Order object.
	 * @return array Result with at least a 'success' key.
	 */
	public function blink_create_schedule( $order ) {
		$order_id = $order->get_id();

		// Mark as attempted up front so a retry of the same hook can't double-book.
		$order->update_meta_data( '_blink_repeat_attempted', 'yes' );
		$order->save();

		Blink_Logger::log( 'Creating repeat schedule', array( 'order_id' => $order_id ) );

		$token = $this->gateway->utils->blink_set_tokens();
		if ( empty( $token ) || empty( $token['access_token'] ) ) {
			Blink_Logger::log( 'Repeat schedule failed: no access token', array( 'order_id' => $order_id ) );
			return array(
				'success' => false,
				'error'   => __( 'Failed to authenticate with payment gateway', 'blink-payment-gateway-for-woocommerce' ),
			);
		}

		$transaction_id = $this->blink_get_transaction_id( $order );

		$frequency    = $this->gateway->repeat_frequency;
		$duration     = max( 1, (int) $this->gateway->repeat_frequency_duration );
		$installments = max( 1, (int) $this->gateway->repeat_installments );
		$type         = ( 1 === (int) $this->gateway->repeat_transaction_type ) ? 1 : 2; // 1 = ECOM, 2 = MOTO.

		$customer_name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );

		$schedule_data = array(
			'payment_type'           => 'fixed_schedule',
			'transaction_id'         => $transaction_id,
			'type'                   => $type,
			'customer_name'          => $customer_name,
			'customer_email'         => $order->get_billing_email(),
			'customer_address'       => trim( $order->get_billing_address_1() . ', ' . $order->get_billing_address_2(), ', ' ),
			'customer_postcode'      => $order->get_billing_postcode(),
			'reference'              => 'WC-' . $order_id . '-repeat',
			'currency'               => $order->get_currency(),
			'frequency'              => $frequency,
			'frequency_duration'     => $duration,
			'start_payment_date'     => $this->blink_get_start_payment_date( $frequency, $duration ),
			'recurring_amount'       => wc_format_decimal( $order->get_total(), 2 ),
			'is_limited_installments' => true,
			'installments'           => $installments,
			'merchant_data'          => blink_get_payment_information( $order_id ),
		);

		$url = $this->gateway->host_url . '/pay/v1/repeat-payments';
		Blink_Logger::log( 'blink_create_schedule() POST repeat-payments', $schedule_data );
		$response = wp_remote_post(
			$url,
			array(
				'method'  => 'POST',
				'headers' => array(
					'Authorization' => 'Bearer ' . $token['access_token'],
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode( $schedule_data ),
				'timeout' => 30,
			)
		);
		Blink_Logger::log( 'blink_create_schedule() POST repeat-payments', Blink_Logger::http_response_context( $response ) );

		if ( is_wp_error( $response ) ) {
			Blink_Logger::log( 'Repeat schedule failed: WP error', array( 'order_id' => $order_id, 'error' => $response->get_error_message() ) );
			$order->add_order_note(
				sprintf(
					/* translators: %s: error message */
					__( 'Blink repeat schedule could not be created: %s', 'blink-payment-gateway-for-woocommerce' ),
					$response->get_error_message()
				)
			);
			return array(
				'success' => false,
				'error'   => $response->get_error_message(),
			);
		}

		$response_code = wp_remote_retrieve_response_code( $response );
		$api_body      = json_decode( wp_remote_retrieve_body( $response ), true );

		// ECOM responses return an acsform for 3DS, which cannot be completed
		// unattended. Surface this so the merchant can switch to MOTO.
		if ( is_array( $api_body ) && ! empty( $api_body['acsform'] ) ) {
			Blink_Logger::log( 'Repeat schedule returned 3DS acsform (ECOM); cannot complete unattended', array( 'order_id' => $order_id ) );
			$order->add_order_note(
				__( 'Blink repeat schedule requires 3DS (ECOM) which cannot be completed automatically. Set the repeat payment type to MOTO in the Blink settings.', 'blink-payment-gateway-for-woocommerce' )
			);
			return array(
				'success' => false,
				'error'   => __( 'Repeat schedule requires 3DS and could not be created automatically.', 'blink-payment-gateway-for-woocommerce' ),
			);
		}

		$schedule_id = $this->blink_extract_schedule_id( $api_body );

		if ( in_array( (int) $response_code, array( 200, 201 ), true ) && ! empty( $schedule_id ) ) {
			$order->update_meta_data( '_blink_repeat_schedule_id', $schedule_id );
			$order->save();

			$note = sprintf(
				/* translators: 1: schedule id, 2: number of payments, 3: every N, 4: frequency unit. */
				__( 'Blink repeat schedule created (Schedule ID: %1$s) — %2$d payments, every %3$d %4$s.', 'blink-payment-gateway-for-woocommerce' ),
				$schedule_id,
				$installments,
				$duration,
				$frequency
			);
			$order->add_order_note( $note );

			Blink_Logger::log( 'Repeat schedule created', array( 'order_id' => $order_id, 'schedule_id' => $schedule_id ) );

			return array(
				'success'     => true,
				'schedule_id' => $schedule_id,
			);
		}

		$error_message = '';
		if ( is_array( $api_body ) ) {
			$error_message = ! empty( $api_body['message'] ) ? $api_body['message'] : ( ! empty( $api_body['error'] ) ? $api_body['error'] : '' );
		}
		if ( empty( $error_message ) ) {
			$error_message = __( 'Unknown error occurred while creating the repeat schedule', 'blink-payment-gateway-for-woocommerce' );
		}

		Blink_Logger::log( 'Repeat schedule failed', array(
			'order_id'      => $order_id,
			'response_code' => $response_code,
			'error'         => $error_message,
		) );
		$order->add_order_note(
			sprintf(
				/* translators: %s: error message */
				__( 'Blink repeat schedule could not be created: %s', 'blink-payment-gateway-for-woocommerce' ),
				$error_message
			)
		);

		return array(
			'success' => false,
			'error'   => $error_message,
		);
	}

	/**
	 * Pull the schedule identifier out of the (loosely documented) API response.
	 *
	 * @param mixed $api_body Decoded response body.
	 * @return string
	 */
	private function blink_extract_schedule_id( $api_body ) {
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
