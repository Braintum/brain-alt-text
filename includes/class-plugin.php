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
 * @since 1.0.0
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
	 * Library run.
	 *
	 * @var Library_Run
	 */
	private Library_Run $run;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		$this->settings    = new Settings();
		$this->jobs        = new Job_Repository();
		$this->attachments = new Attachment_Repository();
		$this->scheduler   = new Scheduler( $this->jobs );
		$this->run         = new Library_Run( $this->settings, $this->jobs, $this->attachments );
	}

	/**
	 * Registers hooks.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function boot(): void {
		add_action( 'add_attachment', array( $this, 'queue_upload' ) );
		add_action( 'delete_attachment', array( $this, 'forget_attachment' ) );
		add_action( 'update_post_meta', array( $this, 'watch_alt_update' ), 10, 4 );
		add_action( 'delete_post_meta', array( $this, 'watch_alt_delete' ), 10, 3 );
		add_action( 'added_post_meta', array( $this, 'watch_alt_saved' ), 10, 4 );
		add_action( 'updated_post_meta', array( $this, 'watch_alt_saved' ), 10, 4 );
		add_action( 'update_option_' . Settings::OPTION, array( $this, 'settings_changed' ) );
		add_action( Scheduler::WORKER_HOOK, array( $this, 'run_worker' ) );
		add_action( Scheduler::MAINTENANCE_HOOK, array( $this, 'run_maintenance' ) );
		add_action( Scheduler::LIBRARY_HOOK, array( $this, 'run_library' ) );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		if ( is_admin() ) {
			( new Admin_Page( $this->settings, $this->jobs, new Provider_Catalog(), $this ) )->boot();
			( new Attachment_Screen( $this ) )->boot();
			( new Media_Library( $this->settings, $this->jobs, $this->attachments, $this ) )->boot();
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'brain-alt-text', new CLI_Command( $this ) );
		}
		add_action( 'admin_init', array( Installer::class, 'maybe_install' ) );
		add_filter( 'wpmu_drop_tables', array( Installer::class, 'add_site_tables' ) );
	}

	/**
	 * Creates the worker with its services.
	 *
	 * @since 1.0.0
	 *
	 * @param AI_Gateway|null $gateway Gateway; the core AI Client by default.
	 * @return Job_Worker
	 */
	public function worker( ?AI_Gateway $gateway = null ): Job_Worker {
		return new Job_Worker( $this->settings, $this->jobs, $this->attachments, new Image_Preparer(), $this->generation( $gateway ), new Rate_Limiter( $this->settings ), new Worker_Lock(), new Worker_Status(), $this->scheduler );
	}

	/**
	 * Creates the service for decisions about one image.
	 *
	 * @since 1.0.0
	 *
	 * @return Review_Service
	 */
	public function reviews(): Review_Service {
		return new Review_Service( $this->settings, $this->jobs, $this->attachments, new Image_Preparer(), $this->generation() );
	}

	/**
	 * Creates the reader for what the screens show about single images.
	 *
	 * @since 1.0.0
	 *
	 * @return Image_State
	 */
	public function image_state(): Image_State {
		return new Image_State( $this->settings, $this->jobs, $this->attachments, $this );
	}

	/**
	 * Creates the queue controls.
	 *
	 * @since 1.0.0
	 *
	 * @return Queue_Control
	 */
	public function queue(): Queue_Control {
		return new Queue_Control( $this->settings, $this->jobs, $this->run, new Worker_Status(), $this->scheduler );
	}

	/**
	 * Creates the overview for the admin page.
	 *
	 * @since 1.0.0
	 *
	 * @return Overview
	 */
	public function overview(): Overview {
		return new Overview( $this->settings, $this->jobs, $this->run, new Rate_Limiter( $this->settings ), new Worker_Status(), new Provider_Catalog() );
	}

	/**
	 * Registers the REST routes.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register_routes(): void {
		( new REST_Controller( $this->settings, $this->jobs, $this->run, $this ) )->register_routes();
	}

	/**
	 * Whether the current user may ask for a paid suggestion for an attachment.
	 *
	 * @since 1.0.0
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public function can_generate( int $attachment_id ): bool {
		return self::can_decide( $attachment_id ) && ( current_user_can( 'manage_options' ) || $this->settings->all()['editors_can_generate'] );
	}

	/**
	 * Whether the current user may decide about the alt text of an attachment.
	 *
	 * @since 1.0.0
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public static function can_decide( int $attachment_id ): bool {
		return 'attachment' === get_post_type( $attachment_id ) && current_user_can( 'upload_files' ) && current_user_can( 'edit_post', $attachment_id );
	}

	/**
	 * Creates the generation pipeline.
	 *
	 * @param AI_Gateway|null $gateway Gateway; the core AI Client by default.
	 * @return Generation_Service
	 */
	private function generation( ?AI_Gateway $gateway = null ): Generation_Service {
		return new Generation_Service( $this->settings, $this->attachments, new Image_Preparer(), new Prompt_Builder(), $gateway ?? new WordPress_AI_Gateway(), new Rate_Limiter( $this->settings ), new Request_Log() );
	}

	/**
	 * Queues a new upload when the site opted in. Never contacts the provider.
	 *
	 * @since 1.0.0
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

		$status = new Worker_Status();
		if ( $this->jobs->enqueue( (int) $attachment_id, 'upload', $settings['apply_mode'], self::UPLOAD_DELAY ) && ! $status->is_blocked() && ! $status->is_paused() ) {
			$this->scheduler->schedule_at( time() + self::UPLOAD_DELAY );
		}
	}

	/**
	 * Deletes the job of a deleted attachment.
	 *
	 * @since 1.0.0
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	public function forget_attachment( $attachment_id ): void {
		if ( Installer::is_installed() ) {
			$this->jobs->delete( (int) $attachment_id );
		}
	}

	/**
	 * Notices when existing alt text is about to be replaced or emptied.
	 *
	 * Text the plugin saves for a person is not such a change.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $meta_id    Meta ID.
	 * @param int    $post_id    Post ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value New value.
	 * @return void
	 */
	public function watch_alt_update( $meta_id, $post_id, $meta_key, $meta_value ): void {
		if ( Attachment_Repository::META_ALT === $meta_key && ! Attachment_Repository::is_saving() && Installer::is_installed() && ! $this->attachments->is_missing_alt( (int) $post_id ) ) {
			$this->jobs->note_manual_change( (int) $post_id, Attachment_Repository::is_blank( $meta_value ) );
		}
	}

	/**
	 * Notices when a person saved alt text while a suggestion was open.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $meta_id    Meta ID.
	 * @param int    $post_id    Post ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value Saved value.
	 * @return void
	 */
	public function watch_alt_saved( $meta_id, $post_id, $meta_key, $meta_value ): void {
		if ( Attachment_Repository::META_ALT === $meta_key && ! Attachment_Repository::is_saving() && is_string( $meta_value ) && ! Attachment_Repository::is_blank( $meta_value ) && Installer::is_installed() ) {
			$this->jobs->note_saved_text( (int) $post_id, $meta_value );
		}
	}

	/**
	 * Notices when existing alt text is about to be deleted.
	 *
	 * @since 1.0.0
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
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function settings_changed(): void {
		if ( Installer::is_installed() ) {
			( new Worker_Status() )->resume();
			$this->queue()->wake();
			// A shorter time to keep the log applies at once.
			( new Request_Log() )->purge( $this->settings->all()['log_days'] );
		}
	}

	/**
	 * Continues the library run from WP-Cron.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function run_library(): void {
		if ( Installer::maybe_install() ) {
			$this->queue()->work_on_library( Job_Worker::TIME_BUDGET );
		}
	}

	/**
	 * Runs the worker from WP-Cron.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function run_worker(): void {
		$this->worker()->run();
	}

	/**
	 * Does all background work that is due, for a server job that replaces WP-Cron.
	 *
	 * @since 1.0.0
	 *
	 * @param int $seconds Start no new images after this time.
	 * @return int Number of processed images.
	 */
	public function work( int $seconds ): int {
		$end = time() + $seconds;
		Server_Job::note();

		if ( (int) wp_next_scheduled( Scheduler::MAINTENANCE_HOOK ) <= time() ) {
			$this->run_maintenance();
			wp_clear_scheduled_hook( Scheduler::MAINTENANCE_HOOK );
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', Scheduler::MAINTENANCE_HOOK );
		}
		$this->queue()->work_on_library( min( $seconds, Job_Worker::TIME_BUDGET ) );

		// One run of the worker is short. It ends with 0 when nothing is due, a limit is reached or another worker is busy.
		$handled = 0;
		while ( time() < $end ) {
			$count = $this->worker()->run();
			if ( 0 === $count ) {
				break;
			}
			$handled += $count;
		}

		return $handled;
	}

	/**
	 * Deletes old jobs and log entries, and restores a lost worker event.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function run_maintenance(): void {
		if ( ! Installer::is_installed() ) {
			return;
		}

		$this->jobs->purge( self::RETENTION_DAYS );
		( new Request_Log() )->purge( $this->settings->all()['log_days'] );
		if ( ! wp_next_scheduled( Scheduler::WORKER_HOOK ) || ! wp_next_scheduled( Scheduler::LIBRARY_HOOK ) ) {
			$this->queue()->wake();
		}
	}

	/**
	 * Version of a script or stylesheet. It changes with the file, so browsers never keep an old copy.
	 *
	 * @since 1.0.0
	 *
	 * @param string $file File name in the assets folder.
	 * @return string
	 */
	public static function asset_version( string $file ): string {
		return BRAIN_ALT_TEXT_VERSION . '-' . (int) filemtime( BRAIN_ALT_TEXT_PATH . 'assets/' . $file );
	}
}
