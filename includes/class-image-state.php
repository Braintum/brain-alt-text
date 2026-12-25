<?php
/**
 * What the screens show about single images.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

/**
 * Describes images for the control in the Media Library, the media popup and the edit screen.
 *
 * Reads local data only. When something is not possible, it says why.
 *
 * @since 1.0.0
 */
class Image_State {

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param Settings              $settings    Settings.
	 * @param Job_Repository        $jobs        Job queue.
	 * @param Attachment_Repository $attachments Attachments.
	 * @param Plugin                $plugin      Service factory.
	 */
	public function __construct(
		private Settings $settings,
		private Job_Repository $jobs,
		private Attachment_Repository $attachments,
		private Plugin $plugin
	) {}

	/**
	 * States of several images. Leaves out everything the user may not edit.
	 *
	 * @since 1.0.0
	 *
	 * @param int[] $ids Attachment IDs.
	 * @return array<int, array<string, mixed>> States by attachment ID.
	 */
	public function get( array $ids ): array {
		_prime_post_caches( $ids, false, true );
		$jobs   = Installer::is_installed() ? $this->jobs->find_many( $ids ) : array();
		$states = array();
		$delay  = null;
		foreach ( $ids as $id ) {
			if ( Plugin::can_decide( $id ) && str_starts_with( (string) get_post_mime_type( $id ), 'image/' ) ) {
				$job = $jobs[ $id ] ?? null;
				if ( $job && null === $delay && self::is_waiting( $job ) ) {
					// The same for all images, so it is looked up once.
					$delay = $this->plugin->overview()->delay();
				}
				$states[ $id ] = $this->describe( $id, $job, (string) $delay );
			}
		}

		return $states;
	}

	/**
	 * Whether a job waits for the background work, so that a person can still generate the text right away.
	 *
	 * @param object $job Job.
	 * @return bool
	 */
	private static function is_waiting( object $job ): bool {
		return in_array( $job->status, array( Job_Repository::QUEUED, Job_Repository::RETRY_WAIT ), true );
	}

	/**
	 * State of one image.
	 *
	 * @param int         $id    Attachment ID.
	 * @param object|null $job   Job.
	 * @param string      $delay Why waiting images are not processed right now.
	 * @return array<string, mixed>
	 */
	private function describe( int $id, ?object $job, string $delay ): array {
		$mark = '';
		if ( get_post_meta( $id, Attachment_Repository::META_DECORATIVE, true ) ) {
			$mark = 'decorative';
		} elseif ( get_post_meta( $id, Attachment_Repository::META_EXCLUDED, true ) ) {
			$mark = 'excluded';
		}

		$status   = $job->status ?? '';
		$eligible = $this->attachments->check_eligible( $id );
		$note     = '';
		$link     = '';
		if ( '' === $mark && is_wp_error( $eligible ) ) {
			$note = $eligible->get_error_message();
		} elseif ( ! $this->settings->can_process() ) {
			$note = __( 'No AI provider is connected yet.', 'brain-alt-text' );
			$link = current_user_can( 'manage_options' ) ? Admin_Page::url( 'settings' ) : '';
		} elseif ( ! $this->plugin->can_generate( $id ) ) {
			$note = __( 'Only administrators can generate alt text on this site.', 'brain-alt-text' );
		} elseif ( $job && self::is_waiting( $job ) ) {
			$note = $delay;
			if ( '' === $note && Job_Repository::RETRY_WAIT === $status && null !== $job->reason ) {
				/* translators: %s: Reason, a full sentence. */
				$note = sprintf( __( '%s It is tried again soon.', 'brain-alt-text' ), Labels::reason( $job->reason ) );
			}
		} elseif ( Job_Repository::FAILED === $status ) {
			$note = Labels::reason( (string) $job->reason );
		}

		return array(
			'id'         => $id,
			'title'      => get_the_title( $id ),
			'alt'        => (string) get_post_meta( $id, Attachment_Repository::META_ALT, true ),
			'mark'       => $mark,
			'busy'       => in_array( $status, Job_Repository::ACTIVE, true ),
			'waiting'    => $job && self::is_waiting( $job ),
			'suggestion' => Job_Repository::REVIEW === $status ? (string) $job->candidate : '',
			'can'        => '' === $mark && ! is_wp_error( $eligible ) && $this->settings->can_process() && $this->plugin->can_generate( $id ),
			'note'       => $note,
			'link'       => $link,
		);
	}
}
