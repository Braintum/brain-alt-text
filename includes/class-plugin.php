<?php
/**
 * Plugin wiring.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

/**
 * Connects the services to WordPress hooks.
 *
 * @since 0.1.0
 */
class Plugin {

	/**
	 * Seconds before a new upload is processed, so WordPress can finish its metadata and sizes.
	 */
	const UPLOAD_DELAY = 30;

	/**
	 * Days to keep finished jobs.
	 */
	const RETENTION_DAYS = 30;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Job queue.
	 *
	 * @var Job_Repository
	 */
	private Job_Repository $jobs;

	/**
	 * Attachments.
	 *
	 * @var Attachment_Repository
	 */
	private Attachment_Repository $attachments;

	/**
	 * Scheduler.
	 *
	 * @var Scheduler
	 */
	private Scheduler $scheduler;

	/**
	 * Constructor.
	 *
	 * @since 0.1.0
	 */
	public function __construct() {
		$this->settings    = new Settings();
		$this->jobs        = new Job_Repository();
		$this->attachments = new Attachment_Repository();
		$this->scheduler   = new Scheduler( $this->jobs );
	}

	/**
	 * Registers hooks.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function boot(): void {
		add_action( 'add_attachment', array( $this, 'queue_upload' ) );
		add_action( 'delete_attachment', array( $this, 'forget_attachment' ) );
		add_action( 'update_post_meta', array( $this, 'watch_alt_update' ), 10, 4 );
		add_action( 'delete_post_meta', array( $this, 'watch_alt_delete' ), 10, 3 );
		add_action( 'update_option_' . Settings::OPTION, array( $this, 'settings_changed' ) );
		add_action( Scheduler::WORKER_HOOK, array( $this, 'run_worker' ) );
		add_action( Scheduler::MAINTENANCE_HOOK, array( $this, 'run_maintenance' ) );
		add_action( 'admin_init', array( Installer::class, 'maybe_install' ) );
		add_filter( 'wpmu_drop_tables', array( Installer::class, 'add_site_tables' ) );
	}

	/**
	 * Creates the worker with its services.
	 *
	 * @since 0.1.0
	 *
	 * @param AI_Gateway|null $gateway Gateway; the core AI Client by default.
	 * @return Job_Worker
	 */
	public function worker( ?AI_Gateway $gateway = null ): Job_Worker {
		$images  = new Image_Preparer();
		$limiter = new Rate_Limiter( $this->settings );
		$service = new Generation_Service( $this->settings, $this->attachments, $images, new Prompt_Builder(), $gateway ?? new WordPress_AI_Gateway(), $limiter );

		return new Job_Worker( $this->settings, $this->jobs, $this->attachments, $images, $service, $limiter, new Worker_Lock(), new Worker_Status(), $this->scheduler );
	}

	/**
	 * Queues a new upload when the site opted in. Never contacts the provider.
	 *
	 * @since 0.1.0
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	public function queue_upload( $attachment_id ): void {
		$settings = $this->settings->all();
		if ( ! $settings['auto_uploads'] || ! $this->settings->can_process() ) {
			return;
		}
		if ( true !== $this->attachments->check_eligible( (int) $attachment_id ) || ! Installer::maybe_install() ) {
			return;
		}

		if ( $this->jobs->enqueue( (int) $attachment_id, 'upload', $settings['apply_mode'], self::UPLOAD_DELAY ) && ! ( new Worker_Status() )->is_blocked() ) {
			$this->scheduler->schedule_at( time() + self::UPLOAD_DELAY );
		}
	}

	/**
	 * Deletes the job of a deleted attachment.
	 *
	 * @since 0.1.0
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	public function forget_attachment( $attachment_id ): void {
		if ( $this->is_installed() ) {
			$this->jobs->delete( (int) $attachment_id );
		}
	}

	/**
	 * Notices when existing alt text is about to be replaced or emptied.
	 *
	 * The worker itself only writes where no text exists, so every such change comes from outside.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $meta_id    Meta ID.
	 * @param int    $post_id    Post ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value New value.
	 * @return void
	 */
	public function watch_alt_update( $meta_id, $post_id, $meta_key, $meta_value ): void {
		if ( Attachment_Repository::META_ALT === $meta_key && $this->is_installed() && ! $this->attachments->is_missing_alt( (int) $post_id ) ) {
			$this->jobs->note_manual_change( (int) $post_id, Attachment_Repository::is_blank( $meta_value ) );
		}
	}

	/**
	 * Notices when existing alt text is about to be deleted.
	 *
	 * @since 0.1.0
	 *
	 * @param int[]  $meta_ids Meta IDs.
	 * @param int    $post_id  Post ID.
	 * @param string $meta_key Meta key.
	 * @return void
	 */
	public function watch_alt_delete( $meta_ids, $post_id, $meta_key ): void {
		if ( Attachment_Repository::META_ALT !== $meta_key || ! $post_id ) {
			return;
		}

		// Other rows remain when the worker removes its own row after losing a race. That is not a person clearing the text.
		if ( count( get_post_meta( (int) $post_id, Attachment_Repository::META_ALT, false ) ) <= count( (array) $meta_ids ) ) {
			$this->watch_alt_update( 0, $post_id, $meta_key, '' );
		}
	}

	/**
	 * Gives the worker a new chance after an administrator saved the settings.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function settings_changed(): void {
		if ( ! $this->is_installed() ) {
			return;
		}

		( new Worker_Status() )->resume();
		if ( $this->settings->can_process() ) {
			$this->scheduler->refresh();
		} else {
			wp_clear_scheduled_hook( Scheduler::WORKER_HOOK );
		}
	}

	/**
	 * Runs the worker from WP-Cron.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function run_worker(): void {
		$this->worker()->run();
	}

	/**
	 * Deletes old jobs and restores a lost worker event.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function run_maintenance(): void {
		if ( ! $this->is_installed() ) {
			return;
		}

		$this->jobs->purge( self::RETENTION_DAYS );
		if ( $this->settings->can_process() && ! ( new Worker_Status() )->is_blocked() && ! wp_next_scheduled( Scheduler::WORKER_HOOK ) ) {
			$this->scheduler->refresh();
		}
	}

	/**
	 * Whether the tables of this site exist.
	 *
	 * @return bool
	 */
	private function is_installed(): bool {
		return Installer::DB_VERSION === (int) get_option( Installer::VERSION_OPTION );
	}
}
