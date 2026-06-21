<?php
/**
 * Plugin Name: GPML WP Offload Media Compat
 * Description: Refreshes GP Media Library file upload entry URLs after WP Offload Media finishes offloading attachments.
 * Version: 0.4.0
 * Author: Abundant Designs
 * Requires PHP: 7.4
 *
 * @package GPML_WP_Offload_Media_Compat
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class DPF_GPML_WP_Offload_Media_Compat {

	const CRON_HOOK    = 'dpf_gpml_womc_refresh_entry_urls';
	const QUEUE_OPTION = 'dpf_gpml_womc_retry_queue';
	const MAX_ATTEMPTS = 5;
	const MAX_QUEUE_ITEMS = 100;
	const RETRY_DELAY  = 60;

	private static $instance = null;

	private $refreshing = false;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		add_filter( 'gform_entry_post_save', array( $this, 'refresh_after_gpml_import' ), 50, 2 );
		add_action( self::CRON_HOOK, array( $this, 'refresh_from_cron' ), 10, 3 );
		add_action( 'init', array( $this, 'maybe_process_due_queue_on_cron' ) );
	}

	public function refresh_after_gpml_import( $entry, $form ) {
		$result = $this->refresh_entry_urls( $entry, $form );

		if ( ! empty( $result['needs_retry'] ) ) {
			$this->schedule_refresh( (int) $entry['id'], (int) $form['id'], 2 );
		}

		return $entry;
	}

	public function refresh_from_cron( $entry_id = 0, $form_id = 0, $attempt = 1 ) {
		$entry_id = absint( $entry_id );
		$form_id  = absint( $form_id );
		$attempt  = max( 1, absint( $attempt ) );

		if ( ! $entry_id || ! $form_id ) {
			$this->process_due_queue( 'cron_hook' );

			return;
		}

		$this->log( 'Cron refresh started.', compact( 'entry_id', 'form_id', 'attempt' ) );

		$result = $this->refresh_entry_urls( $entry_id, $form_id );

		if ( ! empty( $result['needs_retry'] ) && $attempt < self::MAX_ATTEMPTS ) {
			$this->schedule_refresh( $entry_id, $form_id, $attempt + 1 );
		}
	}

	public function maybe_process_due_queue_on_cron() {
		if ( ! ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
			return;
		}

		$this->process_due_queue( 'cron_init' );
	}

	private function refresh_entry_urls( $entry, $form = null ) {
		if ( $this->refreshing || ! class_exists( 'GFAPI' ) ) {
			return array(
				'updated'     => false,
				'needs_retry' => false,
			);
		}

		if ( is_numeric( $entry ) ) {
			$entry = GFAPI::get_entry( $entry );
		}

		if ( is_wp_error( $entry ) || empty( $entry['id'] ) || empty( $entry['form_id'] ) ) {
			$this->log( 'Unable to load entry for refresh.', array( 'entry' => $entry ) );

			return array(
				'updated'     => false,
				'needs_retry' => false,
			);
		}

		if ( is_numeric( $form ) ) {
			$form = GFAPI::get_form( $form );
		} elseif ( ! $form ) {
			$form = GFAPI::get_form( $entry['form_id'] );
		}

		if ( ! $form || empty( $form['fields'] ) ) {
			$this->log( 'Unable to load form for refresh.', array( 'entry_id' => $entry['id'], 'form_id' => $entry['form_id'] ) );

			return array(
				'updated'     => false,
				'needs_retry' => false,
			);
		}

		$updated            = false;
		$needs_retry        = false;

		foreach ( $form['fields'] as $field ) {
			if ( ! $this->is_gpml_file_upload_field( $field ) ) {
				continue;
			}

			$field_id       = (int) $field->id;
			$current_value  = isset( $entry[ (string) $field_id ] ) ? $entry[ (string) $field_id ] : '';
			$current_urls   = $this->field_value_to_urls( $field, $current_value );
			$attachment_ids = $this->get_gpml_attachment_ids( (int) $entry['id'], $field_id );

			if ( empty( $attachment_ids ) ) {
				continue;
			}

			$new_urls       = $current_urls;
			$offloaded_count = 0;

			foreach ( $attachment_ids as $index => $attachment_id ) {
				$url = $this->get_best_attachment_url( $attachment_id, $is_offloaded );

				if ( $url ) {
					$new_urls[ $index ] = $url;
				}

				if ( function_exists( 'as3cf_get_attachment_url' ) && ! $is_offloaded ) {
					$needs_retry = true;
				}

				if ( $is_offloaded ) {
					$offloaded_count++;
				}
			}

			$this->debug(
				'Field URL refresh state.',
				array(
					'entry_id'        => (int) $entry['id'],
					'field_id'        => $field_id,
					'attachment_count' => count( $attachment_ids ),
					'offloaded_count'  => $offloaded_count,
					'field_needs_retry' => function_exists( 'as3cf_get_attachment_url' ) && $offloaded_count < count( $attachment_ids ),
				)
			);

			ksort( $new_urls );
			$new_urls = array_values( array_filter( $new_urls ) );

			if ( empty( $new_urls ) ) {
				continue;
			}

			$new_value = $this->urls_to_field_value( $field, $new_urls );

			if ( empty( $new_value ) || $new_value === $current_value ) {
				if ( $needs_retry ) {
					$this->log(
						'Field value unchanged because one or more attachment URLs are not offloaded yet.',
						array(
							'entry_id' => (int) $entry['id'],
							'field_id' => $field_id,
						)
					);
				}

				continue;
			}

			$this->refreshing = true;
			add_filter( 'gravityview/entry-revisions/add-revision', '__return_false', 9951 );
			$result = GFAPI::update_entry_field( (int) $entry['id'], $field_id, $new_value );
			remove_filter( 'gravityview/entry-revisions/add-revision', '__return_false', 9951 );
			$this->refreshing = false;

			$this->log(
				'Entry field refresh attempted.',
				array(
					'entry_id' => (int) $entry['id'],
					'field_id' => $field_id,
					'result'   => $result,
				)
			);

			if ( true === $result ) {
				$entry[ $field_id ] = $new_value;
				$updated            = true;
			}
		}

		return compact( 'updated', 'needs_retry' );
	}

	private function is_gpml_file_upload_field( $field ) {
		return is_object( $field )
			&& is_callable( array( $field, 'get_input_type' ) )
			&& 'fileupload' === $field->get_input_type()
			&& ! empty( $field->uploadMediaLibrary );
	}

	private function get_gpml_attachment_ids( $entry_id, $field_id ) {
		if ( ! function_exists( 'gform_get_meta' ) ) {
			return array();
		}

		$ids = gform_get_meta( $entry_id, sprintf( 'gpml_ids_%d', $field_id ) );
		if ( empty( $ids ) ) {
			return array();
		}

		$attachment_ids = array();
		$ids            = is_array( $ids ) ? $ids : array( $ids );

		foreach ( $ids as $index => $id ) {
			$id = absint( $id );
			if ( $id ) {
				$attachment_ids[ $index ] = $id;
			}
		}

		return $attachment_ids;
	}

	private function get_best_attachment_url( $attachment_id, &$is_offloaded ) {
		$is_offloaded = false;
		$url          = false;

		if ( function_exists( 'as3cf_get_attachment_url' ) ) {
			$url = as3cf_get_attachment_url( $attachment_id, null, true );

			if ( $url && ! is_wp_error( $url ) ) {
				$is_offloaded = true;

				return $url;
			}
		}

		$url = wp_get_attachment_url( $attachment_id );

		return $url && ! is_wp_error( $url ) ? $url : false;
	}

	private function field_value_to_urls( $field, $value ) {
		if ( is_callable( array( $field, 'to_array' ) ) ) {
			return $field->to_array( $value );
		}

		$decoded = json_decode( (string) $value, true );

		return is_array( $decoded ) ? $decoded : array_filter( array( $value ) );
	}

	private function urls_to_field_value( $field, $urls ) {
		if ( ! empty( $field->multipleFiles ) ) {
			return is_callable( array( $field, 'to_string' ) ) ? $field->to_string( $urls ) : wp_json_encode( $urls );
		}

		return reset( $urls );
	}

	private function schedule_refresh( $entry_id, $form_id, $attempt ) {
		$entry_id = absint( $entry_id );
		$form_id  = absint( $form_id );
		$attempt  = absint( $attempt );

		if ( ! $entry_id || ! $form_id || ! $attempt || $attempt > self::MAX_ATTEMPTS ) {
			return;
		}

		$queue = $this->get_queue();
		$key   = $this->get_queue_key( $entry_id, $form_id );

		if ( isset( $queue[ $key ] ) && (int) $queue[ $key ]['attempt'] >= $attempt ) {
			$this->log(
				'Refresh retry already queued.',
				array(
					'entry_id' => $entry_id,
					'form_id'  => $form_id,
					'attempt'  => (int) $queue[ $key ]['attempt'],
					'next_run' => (int) $queue[ $key ]['next_run'],
				)
			);

			return;
		}

		$next_run = time() + self::RETRY_DELAY;

		$queue[ $key ] = array(
			'entry_id' => $entry_id,
			'form_id'  => $form_id,
			'attempt'  => $attempt,
			'next_run' => $next_run,
		);

		$queue = $this->trim_queue( $queue );
		$this->update_queue( $queue );
		$result = $this->ensure_queue_event_scheduled( $next_run );

		$this->log(
			'Queued refresh retry.',
			array(
				'entry_id' => $entry_id,
				'form_id'  => $form_id,
				'attempt'  => $attempt,
				'next_run' => $next_run,
				'scheduled_event_result' => is_wp_error( $result ) ? $result->get_error_message() : $result,
			)
		);
	}

	private function process_due_queue( $source ) {
		$queue = $this->get_queue();
		$now   = time();
		$due   = array();

		foreach ( $queue as $key => $item ) {
			if ( empty( $item['next_run'] ) || (int) $item['next_run'] > $now ) {
				continue;
			}

			$due[ $key ] = $item;
			unset( $queue[ $key ] );
		}

		$this->debug(
			'Queue processor checked for due refreshes.',
			array(
				'source'      => $source,
				'queue_count' => count( $queue ) + count( $due ),
				'due_count'   => count( $due ),
			)
		);

		if ( empty( $due ) ) {
			$this->update_queue( $queue );
			$this->ensure_next_queue_event_scheduled( $queue );

			return;
		}

		$this->update_queue( $queue );

		foreach ( $due as $item ) {
			$entry_id = absint( $item['entry_id'] ?? 0 );
			$form_id  = absint( $item['form_id'] ?? 0 );
			$attempt  = max( 1, absint( $item['attempt'] ?? 1 ) );

			if ( ! $entry_id || ! $form_id ) {
				continue;
			}

			$this->log( 'Queued refresh started.', compact( 'entry_id', 'form_id', 'attempt' ) );

			$result = $this->refresh_entry_urls( $entry_id, $form_id );

			if ( ! empty( $result['needs_retry'] ) && $attempt < self::MAX_ATTEMPTS ) {
				$this->schedule_refresh( $entry_id, $form_id, $attempt + 1 );
			}
		}

		$this->ensure_next_queue_event_scheduled( $this->get_queue() );
	}

	private function ensure_next_queue_event_scheduled( $queue ) {
		if ( empty( $queue ) ) {
			return false;
		}

		$next_run = null;
		foreach ( $queue as $item ) {
			if ( empty( $item['next_run'] ) ) {
				continue;
			}

			$next_run = is_null( $next_run ) ? (int) $item['next_run'] : min( $next_run, (int) $item['next_run'] );
		}

		if ( ! $next_run ) {
			return false;
		}

		return $this->ensure_queue_event_scheduled( $next_run );
	}

	private function ensure_queue_event_scheduled( $timestamp ) {
		$next_scheduled = wp_next_scheduled( self::CRON_HOOK );
		if ( $next_scheduled ) {
			return true;
		}

		return wp_schedule_single_event( max( time(), (int) $timestamp ), self::CRON_HOOK, array(), true );
	}

	private function get_queue() {
		$queue = get_option( self::QUEUE_OPTION, array() );

		return is_array( $queue ) ? $queue : array();
	}

	private function trim_queue( $queue ) {
		if ( count( $queue ) <= self::MAX_QUEUE_ITEMS ) {
			return $queue;
		}

		uasort(
			$queue,
			function ( $a, $b ) {
				return (int) $a['next_run'] <=> (int) $b['next_run'];
			}
		);

		return array_slice( $queue, - self::MAX_QUEUE_ITEMS, null, true );
	}

	private function update_queue( $queue ) {
		update_option( self::QUEUE_OPTION, $queue, false );
	}

	private function get_queue_key( $entry_id, $form_id ) {
		return sprintf( '%d:%d', absint( $entry_id ), absint( $form_id ) );
	}

	private function log( $message, $context = array() ) {
		if ( ! ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) ) {
			return;
		}

		error_log( '[GPML WP Offload Media Compat] ' . $message . ( $context ? ' ' . print_r( $context, true ) : '' ) );
	}

	private function debug( $message, $context = array() ) {
		$debug_enabled = defined( 'DPF_GPML_WOMC_DEBUG' ) ? DPF_GPML_WOMC_DEBUG : ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG );

		if ( ! $debug_enabled ) {
			return;
		}

		error_log( '[GPML WP Offload Media Compat] ' . $message . ( $context ? ' ' . print_r( $context, true ) : '' ) );
	}
}

add_action( 'plugins_loaded', array( 'DPF_GPML_WP_Offload_Media_Compat', 'instance' ) );
