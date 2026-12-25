<?php
/**
 * Decisions a person makes about one image.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

/**
 * Asks for a suggestion, approves or rejects it, and marks images. Callers check capabilities.
 *
 * Errors carry the HTTP status for the REST API in their data.
 *
 * @since 1.0.0
 */
class Review_Service {

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param Settings              $settings    Settings.
	 * @param Job_Repository        $jobs        Job queue.
	 * @param Attachment_Repository $attachments Attachments.
	 * @param Image_Preparer        $images      Image preparer.
	 * @param Generation_Service    $service     Generation pipeline.
	 */
	public function __construct(
		private Settings $settings,
		private Job_Repository $jobs,
		private Attachment_Repository $attachments,
		private Image_Preparer $images,
		private Generation_Service $service
	) {}

	/**
	 * Generates a suggestion right now and keeps it for review. Never changes alt text.
	 *
	 * @since 1.0.0
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return Suggestion|\WP_Error
	 */
	public function generate( int $attachment_id ) {
		if ( ! $this->settings->can_process() ) {
			return $this->not_approved();
		}
		$eligible = $this->attachments->check_eligible( $attachment_id );
		if ( is_wp_error( $eligible ) ) {
			return $this->with_status( $eligible );
		}

		// Taking the job first makes sure that a double click sends one request.
		$job = Installer::maybe_install() ? $this->jobs->begin_manual( $attachment_id, Job_Worker::LEASE ) : null;
		if ( ! $job ) {
			return new \WP_Error( 'brain_alt_text_busy', __( 'A suggestion for this image is already being generated.', 'brain-alt-text' ), array( 'status' => 409 ) );
		}

		$fingerprint = $this->settings->fingerprint();
		$suggestion  = $this->service->suggest( $attachment_id );
		if ( is_wp_error( $suggestion ) ) {
			$this->jobs->restore( $job );
			return $this->with_status( $suggestion );
		}

		$this->jobs->record(
			$job,
			array(
				'candidate'            => $suggestion->alt_text,
				'provider_id'          => $suggestion->provider_id,
				'model_id'             => $suggestion->model_id,
				'settings_fingerprint' => $fingerprint,
				'source_fingerprint'   => $suggestion->fingerprint,
			)
		);
		$reason = $suggestion->reasons[0] ?? ( Suggestion::STATUS_OK === $suggestion->status ? 'requested' : $suggestion->status );
		if ( ! $this->jobs->finish( $job, Job_Repository::REVIEW, $reason ) ) {
			return new \WP_Error( 'brain_alt_text_changed', __( 'The image was changed or canceled while the suggestion was generated. Nothing was saved.', 'brain-alt-text' ), array( 'status' => 409 ) );
		}

		return $suggestion;
	}

	/**
	 * Saves approved, possibly edited text for an open review.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $alt           Approved text, unslashed.
	 * @param string $expected      Alt text the person saw.
	 * @return true|\WP_Error
	 */
	public function approve( int $attachment_id, string $alt, string $expected ) {
		if ( ! $this->settings->can_process() ) {
			return $this->not_approved();
		}
		$job = Installer::is_installed() ? $this->jobs->find( $attachment_id ) : null;
		if ( ! $job || Job_Repository::REVIEW !== $job->status ) {
			return new \WP_Error( 'brain_alt_text_no_review', __( 'This suggestion is no longer open. Reload the page.', 'brain-alt-text' ), array( 'status' => 409 ) );
		}
		$eligible = $this->attachments->check_eligible( $attachment_id );
		if ( is_wp_error( $eligible ) ) {
			return $this->with_status( $eligible );
		}
		if ( $this->images->fingerprint( $attachment_id ) !== $job->source_fingerprint ) {
			return new \WP_Error( 'brain_alt_text_image_changed', __( 'The image file changed after this text was suggested. Generate a new suggestion.', 'brain-alt-text' ), array( 'status' => 409 ) );
		}

		$alt = trim( (string) preg_replace( '/\s+/u', ' ', $alt ) );
		// A person can judge what the server cannot verify automatically. All other rules apply to approved text, too.
		$problems = array_diff( Output_Policy::from_settings( $this->settings->all() )->check( $alt ), array( 'vocabulary_not_verifiable' ) );
		if ( array() !== $problems ) {
			return new \WP_Error( 'brain_alt_text_rejected', implode( ' ', array_map( array( Labels::class, 'reason' ), $problems ) ), array( 'status' => 422 ) );
		}

		if ( ! $this->attachments->save_approved_alt( $attachment_id, $alt, $expected ) ) {
			return new \WP_Error( 'brain_alt_text_stale', __( 'The alt text was changed by someone else. Reload the page and check it.', 'brain-alt-text' ), array( 'status' => 409 ) );
		}
		$this->jobs->end_review( $attachment_id, true );

		return true;
	}

	/**
	 * Saves text a person wrote. As in the alt text field of WordPress, the rules for generated text do not apply.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $alt           Text, unslashed. May be empty.
	 * @param string $expected      Alt text the person saw.
	 * @return true|\WP_Error
	 */
	public function write( int $attachment_id, string $alt, string $expected ) {
		if ( (string) get_post_meta( $attachment_id, Attachment_Repository::META_ALT, true ) !== $expected ) {
			return new \WP_Error( 'brain_alt_text_stale', __( 'The alt text was changed by someone else. Reload the page and check it.', 'brain-alt-text' ), array( 'status' => 409 ) );
		}

		// The watchers in Plugin record this like any other change by a person.
		update_post_meta( $attachment_id, Attachment_Repository::META_ALT, wp_slash( sanitize_text_field( $alt ) ) );

		return true;
	}

	/**
	 * Rejects a suggestion. The image is not suggested again automatically.
	 *
	 * @since 1.0.0
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public function dismiss( int $attachment_id ): bool {
		return Installer::is_installed() && $this->jobs->end_review( $attachment_id, false );
	}

	/**
	 * Marks an image as decorative or excluded, or removes the mark. Existing alt text is never changed.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $mark          Either decorative or excluded.
	 * @param bool   $marked        Whether the mark is set.
	 * @return void
	 */
	public function mark( int $attachment_id, string $mark, bool $marked ): void {
		$key = 'decorative' === $mark ? Attachment_Repository::META_DECORATIVE : Attachment_Repository::META_EXCLUDED;
		if ( (bool) get_post_meta( $attachment_id, $key, true ) === $marked ) {
			return;
		}

		if ( $marked ) {
			update_post_meta( $attachment_id, $key, '1' );
		} else {
			delete_post_meta( $attachment_id, $key );
		}
		if ( ! Installer::is_installed() ) {
			return;
		}
		if ( $marked ) {
			$this->jobs->note_mark( $attachment_id, $mark );
		} else {
			$this->jobs->forget_mark( $attachment_id, $mark );
		}
	}

	/**
	 * Error for a site that has not approved processing.
	 *
	 * @return \WP_Error
	 */
	private function not_approved(): \WP_Error {
		return new \WP_Error( 'brain_alt_text_no_consent', __( 'AI processing is not approved and switched on for this site.', 'brain-alt-text' ), array( 'status' => 403 ) );
	}

	/**
	 * Adds the HTTP status to an error from another service.
	 *
	 * @param \WP_Error $error Error.
	 * @return \WP_Error
	 */
	private function with_status( \WP_Error $error ): \WP_Error {
		$data = (array) $error->get_error_data();
		$code = substr( (string) $error->get_error_code(), strlen( 'brain_alt_text_' ) );

		if ( 'limit_reached' === $code || 'rate_limited' === $code ) {
			$status = 429;
		} elseif ( ! empty( $data['attempted'] ) || in_array( $code, array( 'provider_error', ...Job_Worker::SITE_ERRORS ), true ) ) {
			$status = 502;
		} else {
			$status = 422;
		}

		return new \WP_Error( $error->get_error_code(), $error->get_error_message(), array( 'status' => $status ) );
	}
}
