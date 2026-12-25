<?php
/**
 * REST routes for the admin screens.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

/**
 * Purpose-limited routes. No route accepts a prompt, provider, model, path or URL.
 *
 * Site-wide actions need manage_options. Actions on one image also need the
 * right to edit that image.
 *
 * @since 1.0.0
 */
class REST_Controller {

	const ROUTE_NAMESPACE = 'brain-alt-text/v1';

	/**
	 * Seconds a browser request may spend on a library run.
	 */
	const LIBRARY_TIME = 3;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param Settings       $settings Settings.
	 * @param Job_Repository $jobs     Job queue.
	 * @param Library_Run    $run      Library run.
	 * @param Plugin         $plugin   Service factory.
	 */
	public function __construct(
		private Settings $settings,
		private Job_Repository $jobs,
		private Library_Run $run,
		private Plugin $plugin
	) {}

	/**
	 * Registers all routes.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register_routes(): void {
		$manage = static fn(): bool => current_user_can( 'manage_options' );
		$decide = static fn( \WP_REST_Request $request ): bool => Plugin::can_decide( (int) $request['id'] );

		$this->route( '/status', 'GET', array( $this, 'status' ), $manage );
		$this->route( '/models', 'POST', fn() => $this->models(), $manage );
		$this->route( '/library/scan', 'POST', array( $this, 'scan' ), $manage, array( 'include_blank' => $this->boolean() ) );
		$this->route( '/library/continue', 'POST', array( $this, 'continue_library' ), $manage );
		$this->route(
			'/library/start',
			'POST',
			array( $this, 'start' ),
			$manage,
			array(
				'run' => array(
					'type'     => 'string',
					'format'   => 'uuid',
					'required' => true,
				),
			)
		);
		$this->route(
			'/queue/(?P<action>pause|resume|cancel|retry-failed)',
			'POST',
			array( $this, 'queue' ),
			$manage
		);

		$this->route( '/queue/work', 'POST', array( $this, 'work' ), $manage );
		$this->route(
			'/attachments',
			'GET',
			array( $this, 'attachments' ),
			static fn(): bool => current_user_can( 'upload_files' ),
			array(
				'ids' => array(
					'type'     => 'array',
					'items'    => array( 'type' => 'integer' ),
					'maxItems' => 200,
					'required' => true,
				),
			)
		);
		$this->route(
			'/attachments/(?P<id>\d+)/alt',
			'POST',
			array( $this, 'write' ),
			$decide,
			array(
				'alt'      => $this->text(),
				'expected' => $this->text(),
			)
		);
		$this->route( '/attachments/(?P<id>\d+)/generate', 'POST', array( $this, 'generate' ), fn( \WP_REST_Request $request ): bool => $this->plugin->can_generate( (int) $request['id'] ) );
		$this->route(
			'/attachments/(?P<id>\d+)/approve',
			'POST',
			array( $this, 'approve' ),
			$decide,
			array(
				'alt'      => $this->text(),
				'expected' => $this->text(),
			)
		);
		$this->route(
			'/attachments/(?P<id>\d+)/mark',
			'POST',
			array( $this, 'mark' ),
			$decide,
			array(
				'mark'   => array(
					'type'     => 'string',
					'enum'     => array( 'decorative', 'excluded' ),
					'required' => true,
				),
				'marked' => $this->boolean(),
			)
		);
		$this->route( '/attachments/(?P<id>\d+)/dismiss', 'POST', array( $this, 'dismiss' ), $decide );
		$this->route(
			'/attachments/(?P<id>\d+)/(?P<action>cancel|retry)',
			'POST',
			array( $this, 'job' ),
			static fn( \WP_REST_Request $request ): bool => $manage() && $decide( $request )
		);
	}

	/**
	 * State for the overview.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function status() {
		return Installer::maybe_install() ? $this->plugin->overview()->get() : $this->not_installed();
	}

	/**
	 * Starts to count images.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function scan( \WP_REST_Request $request ) {
		if ( ! Installer::maybe_install() ) {
			return $this->not_installed();
		}
		if ( ! $this->run->start_scan( $request['include_blank'] ) ) {
			return $this->conflict( __( 'A library run is already active.', 'brain-alt-text' ) );
		}

		return $this->continue_library();
	}

	/**
	 * Starts to queue the counted images.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function start( \WP_REST_Request $request ) {
		if ( ! Installer::maybe_install() ) {
			return $this->not_installed();
		}
		if ( ! $this->settings->can_process() ) {
			return new \WP_Error( 'brain_alt_text_no_consent', __( 'Approve the provider and switch processing on first.', 'brain-alt-text' ), array( 'status' => 403 ) );
		}
		if ( ! $this->run->start_queueing( $request['run'] ) ) {
			return $this->conflict( __( 'This scan is no longer current. Scan the library again.', 'brain-alt-text' ) );
		}

		return $this->continue_library();
	}

	/**
	 * Does the next part of an active run.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function continue_library() {
		if ( ! Installer::maybe_install() ) {
			return $this->not_installed();
		}
		$this->plugin->queue()->work_on_library( self::LIBRARY_TIME );

		return $this->status();
	}

	/**
	 * Pauses, resumes, cancels or retries the queue.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function queue( \WP_REST_Request $request ) {
		if ( ! Installer::maybe_install() ) {
			return $this->not_installed();
		}

		$queue = $this->plugin->queue();
		switch ( $request['action'] ) {
			case 'pause':
				$queue->pause();
				break;
			case 'resume':
				$queue->resume();
				break;
			case 'cancel':
				$queue->cancel();
				break;
			case 'retry-failed':
				$queue->retry_failed();
				break;
		}

		return $this->status();
	}

	/**
	 * Processes the next images right now, for sites on which WP-Cron does not run.
	 *
	 * The screens call this only after a person started or continued the work there. The worker applies its lock,
	 * the limits and the approval as always.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function work() {
		if ( ! Installer::maybe_install() ) {
			return $this->not_installed();
		}
		$this->plugin->run_worker();

		return $this->status();
	}

	/**
	 * States of images for the control in the Media Library. Images the user may not edit are left out.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<int, array<string, mixed>>
	 */
	public function attachments( \WP_REST_Request $request ): array {
		return array_values( $this->plugin->image_state()->get( array_map( 'intval', $request['ids'] ) ) );
	}

	/**
	 * Saves text a person wrote.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function write( \WP_REST_Request $request ) {
		$saved = $this->plugin->reviews()->write( (int) $request['id'], $request['alt'], $request['expected'] );

		return is_wp_error( $saved ) ? $saved : array( 'message' => __( 'Saved', 'brain-alt-text' ) );
	}

	/**
	 * Generates a suggestion for one image.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function generate( \WP_REST_Request $request ) {
		$suggestion = $this->plugin->reviews()->generate( (int) $request['id'] );
		if ( is_wp_error( $suggestion ) ) {
			return $suggestion;
		}

		$reasons = $suggestion->reasons;
		if ( Suggestion::STATUS_DECORATIVE === $suggestion->status ) {
			array_unshift( $reasons, Suggestion::STATUS_DECORATIVE );
		}

		return array(
			'alt'      => $suggestion->alt_text,
			'notes'    => array_map( array( Labels::class, 'reason' ), $reasons ),
			'provider' => ( new Provider_Catalog() )->name( $suggestion->provider_id ),
			'model'    => $suggestion->model_id,
		);
	}

	/**
	 * Saves approved text.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function approve( \WP_REST_Request $request ) {
		$saved = $this->plugin->reviews()->approve( (int) $request['id'], $request['alt'], $request['expected'] );

		return is_wp_error( $saved ) ? $saved : $this->done( Job_Repository::SUCCEEDED );
	}

	/**
	 * Rejects a suggestion.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function dismiss( \WP_REST_Request $request ) {
		return $this->plugin->reviews()->dismiss( (int) $request['id'] )
			? $this->done( Job_Repository::SKIPPED, Job_Repository::REASON_DISMISSED )
			: $this->conflict( __( 'This suggestion is no longer open. Reload the page.', 'brain-alt-text' ) );
	}

	/**
	 * Marks an image or removes a mark.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>
	 */
	public function mark( \WP_REST_Request $request ): array {
		$this->plugin->reviews()->mark( (int) $request['id'], $request['mark'], $request['marked'] );

		return $request['marked']
			? $this->done( Job_Repository::SKIPPED, $request['mark'] )
			: array( 'message' => __( 'The mark was removed. The next library scan can include this image again.', 'brain-alt-text' ) );
	}

	/**
	 * Cancels or retries the job of one image.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function job( \WP_REST_Request $request ) {
		if ( ! Installer::maybe_install() ) {
			return $this->not_installed();
		}

		$cancel  = 'cancel' === $request['action'];
		$changed = $cancel ? $this->jobs->cancel( (int) $request['id'] ) : $this->jobs->retry( (int) $request['id'] );
		if ( ! $changed ) {
			return $this->conflict( __( 'The status of this image changed. Reload the page.', 'brain-alt-text' ) );
		}
		$this->plugin->queue()->wake();

		return $this->done( $cancel ? Job_Repository::CANCELED : Job_Repository::QUEUED );
	}

	/**
	 * Loads the models of the approved provider and returns the options for the dropdown.
	 *
	 * @return array<int, array{id: string, name: string, group: string}>|\WP_Error
	 */
	private function models() {
		$models = ( new Provider_Catalog() )->models( $this->settings );
		if ( is_wp_error( $models ) ) {
			return $models;
		}

		$settings = $this->settings->all();
		$list     = array();
		foreach ( ( new Settings_Screen( $this->settings, new Provider_Catalog() ) )->models( $settings['provider_id'], $settings['model_id'] ) as $group => $options ) {
			foreach ( $options as $id => $name ) {
				$list[] = array(
					'id'    => (string) $id,
					'name'  => $name,
					'group' => $group,
				);
			}
		}

		return $list;
	}

	/**
	 * Registers one route.
	 *
	 * @param string   $path       Path.
	 * @param string   $method     HTTP method.
	 * @param callable $callback   Callback.
	 * @param callable $permission Permission callback.
	 * @param array    $args       Argument schema.
	 * @return void
	 */
	private function route( string $path, string $method, callable $callback, callable $permission, array $args = array() ): void {
		register_rest_route(
			self::ROUTE_NAMESPACE,
			$path,
			array(
				'methods'             => $method,
				'callback'            => $callback,
				'permission_callback' => $permission,
				'args'                => $args,
			)
		);
	}

	/**
	 * Schema of a required boolean.
	 *
	 * @return array<string, mixed>
	 */
	private function boolean(): array {
		return array(
			'type'     => 'boolean',
			'required' => true,
		);
	}

	/**
	 * Schema of a required text. Its content is checked by the review service.
	 *
	 * @return array<string, mixed>
	 */
	private function text(): array {
		return array(
			'type'      => 'string',
			'required'  => true,
			'maxLength' => 65535,
		);
	}

	/**
	 * Response after a job changed.
	 *
	 * @param string $status New status.
	 * @param string $reason Reason code.
	 * @return array{message: string}
	 */
	private function done( string $status, string $reason = '' ): array {
		return array( 'message' => Labels::status( $status ) . ( '' === $reason ? '' : ': ' . Labels::reason( $reason ) ) );
	}

	/**
	 * Error when the state changed meanwhile.
	 *
	 * @param string $message Message.
	 * @return \WP_Error
	 */
	private function conflict( string $message ): \WP_Error {
		return new \WP_Error( 'brain_alt_text_conflict', $message, array( 'status' => 409 ) );
	}

	/**
	 * Error when the tables cannot be created.
	 *
	 * @return \WP_Error
	 */
	private function not_installed(): \WP_Error {
		return new \WP_Error( 'brain_alt_text_not_installed', __( 'The database tables of Brain Alt Text could not be created.', 'brain-alt-text' ), array( 'status' => 500 ) );
	}
}
