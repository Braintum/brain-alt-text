<?php
/**
 * Media > Brain Alt Text.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

/**
 * Dashboard, review, log, settings and support in one page with tabs.
 *
 * Opening a tab reads local data only. It never contacts a provider and never starts work.
 *
 * @since 1.0.0
 */
class Admin_Page {

	const SLUG = 'brain-alt-text';

	/**
	 * Hook suffix of the page.
	 *
	 * @var string
	 */
	private string $hook = '';

	/**
	 * List of images, created before the page is printed.
	 *
	 * @var Job_List_Table|null
	 */
	private ?Job_List_Table $table = null;

	/**
	 * Log tab, once it is prepared.
	 *
	 * @var Log_Screen|null
	 */
	private ?Log_Screen $log = null;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param Settings         $settings Settings.
	 * @param Job_Repository   $jobs     Job queue.
	 * @param Provider_Catalog $catalog  Providers.
	 * @param Plugin           $plugin   Service factory.
	 */
	public function __construct(
		private Settings $settings,
		private Job_Repository $jobs,
		private Provider_Catalog $catalog,
		private Plugin $plugin
	) {}

	/**
	 * Registers hooks.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function boot(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( BRAIN_ALT_TEXT_FILE ), array( $this, 'action_links' ) );
		add_action( 'admin_init', array( $this, 'add_privacy_text' ) );
		$this->settings_screen()->boot();
		$this->log_screen()->boot();
	}

	/**
	 * Suggests text for the privacy policy of the site.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function add_privacy_text(): void {
		$paragraphs = array(
			__( 'This site can use an AI service to write alternative text for images in its Media Library. This happens only if an administrator approved the service.', 'brain-alt-text' ),
			__( 'For each image, a reduced copy without camera and location data is sent to the service, together with language and wording rules of this site. If the administrator chose so, the title of the image is sent as well. Images can show people. Names, email addresses and IP addresses of visitors are not sent.', 'brain-alt-text' ),
			__( 'The service processes the image under its own terms and decides how long it keeps the data. [Name the service and link to its privacy policy.]', 'brain-alt-text' ),
			__( 'This site stores the status of each processed image, the name of the service and model, and suggested text until someone reviews it. Finished entries are deleted after 30 days, except the note that someone rejected or removed a text. A log lists the time, result and size of each request to the service, without the image or the text. [State how long you keep the log. The default is 90 days.]', 'brain-alt-text' ),
		);
		$text       = '<p class="privacy-policy-tutorial">' . esc_html__( 'Use this text if you approved an AI provider in Brain Alt Text, and complete the part in brackets.', 'brain-alt-text' ) . '</p>';
		foreach ( $paragraphs as $paragraph ) {
			$text .= '<p>' . esc_html( $paragraph ) . '</p>';
		}

		wp_add_privacy_policy_content( 'Brain Alt Text', $text );
	}

	/**
	 * Address of a tab.
	 *
	 * @since 1.0.0
	 *
	 * @param string $tab  Tab: overview, images, log, settings or support.
	 * @param array  $args More query arguments.
	 * @return string
	 */
	public static function url( string $tab = 'overview', array $args = array() ): string {
		return add_query_arg(
			array(
				'page' => self::SLUG,
				'tab'  => $tab,
			) + $args,
			admin_url( 'upload.php' )
		);
	}

	/**
	 * Adds the page to the Media menu.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function add_menu(): void {
		$this->hook = (string) add_media_page( __( 'Brain Alt Text', 'brain-alt-text' ), __( 'Brain Alt Text', 'brain-alt-text' ), 'manage_options', self::SLUG, array( $this, 'render' ) );
		add_action( 'load-' . $this->hook, array( $this, 'prepare' ) );
	}

	/**
	 * Creates the lists before output starts, because they register their columns with the screen.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function prepare(): void {
		if ( 'images' === $this->tab() && Installer::maybe_install() ) {
			$this->table = new Job_List_Table( $this->jobs, $this->catalog, $this->settings->can_process() );
			$this->table->prepare_items();
		} elseif ( 'log' === $this->tab() && Installer::maybe_install() ) {
			$this->log = $this->log_screen();
			$this->log->prepare();
		}
	}

	/**
	 * Adds a link on the Plugins screen.
	 *
	 * @since 1.0.0
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public function action_links( $links ): array {
		$links = (array) $links;
		if ( current_user_can( 'manage_options' ) ) {
			array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url( self::url( 'settings' ) ), esc_html__( 'Settings', 'brain-alt-text' ) ) );
		}

		return $links;
	}

	/**
	 * Loads scripts and styles on this page only.
	 *
	 * @since 1.0.0
	 *
	 * @param string $hook Hook suffix of the current page.
	 * @return void
	 */
	public function enqueue( $hook ): void {
		if ( '' === $this->hook || $hook !== $this->hook ) {
			return;
		}

		$url = plugin_dir_url( BRAIN_ALT_TEXT_FILE );
		wp_enqueue_style( 'brain-alt-text-control', $url . 'assets/control.css', array(), Plugin::asset_version( 'control.css' ) );
		wp_enqueue_style( 'brain-alt-text-admin', $url . 'assets/admin.css', array( 'brain-alt-text-control' ), Plugin::asset_version( 'admin.css' ) );
		wp_enqueue_script( 'brain-alt-text-admin', $url . 'assets/admin.js', array( 'wp-api-fetch', 'wp-i18n', 'wp-a11y' ), Plugin::asset_version( 'admin.js' ), array( 'in_footer' => true ) );
		wp_set_script_translations( 'brain-alt-text-admin', 'brain-alt-text' );
		if ( 'overview' === $this->tab() ) {
			$status = Installer::maybe_install() ? $this->plugin->overview()->get() : null;
			wp_add_inline_script( 'brain-alt-text-admin', 'window.brainAltTextStatus = ' . wp_json_encode( $status, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES ) . ';', 'before' );
		}
	}

	/**
	 * Prints the page.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function render(): void {
		$current = $this->tab();
		$tabs    = array(
			'overview' => __( 'Dashboard', 'brain-alt-text' ),
			'images'   => __( 'Review', 'brain-alt-text' ),
			'log'      => __( 'Log', 'brain-alt-text' ),
			'settings' => __( 'Settings', 'brain-alt-text' ),
			'support'  => __( 'Support', 'brain-alt-text' ),
		);

		$open = Installer::is_installed() ? $this->jobs->counts()[ Job_Repository::REVIEW ] : 0;

		echo '<div class="wrap brain-alt-text"><header class="bat-header"><div class="bat-brand"><img src="' . esc_url( plugin_dir_url( BRAIN_ALT_TEXT_FILE ) . 'assets/logo.svg' ) . '" alt="" width="40" height="40"><h1>' . esc_html__( 'Brain Alt Text', 'brain-alt-text' ) . '</h1></div>';
		$this->render_connection();
		echo '</header>';
		// WordPress moves notices below this line.
		echo '<hr class="wp-header-end">';
		echo '<nav class="bat-tabs" aria-label="' . esc_attr__( 'Sections', 'brain-alt-text' ) . '">';
		foreach ( $tabs as $tab => $label ) {
			printf(
				'<a href="%s"%s>%s%s</a>',
				esc_url( self::url( $tab ) ),
				$tab === $current ? ' aria-current="page"' : '',
				esc_html( $label ),
				'images' === $tab && $open > 0 ? ' <span class="bat-count">' . esc_html( number_format_i18n( $open ) ) . '</span>' : ''
			);
		}
		echo '</nav>';
		settings_errors();

		if ( ! Installer::is_installed() ) {
			wp_admin_notice( __( 'The database tables of Brain Alt Text could not be created.', 'brain-alt-text' ), array( 'type' => 'error' ) );
		}

		if ( 'support' === $current ) {
			// Also there when something is broken.
			( new Support_Screen( $this->settings, $this->jobs ) )->render();
		} elseif ( Installer::is_installed() ) {
			$this->render_tab( $current );
		}
		echo '</div>';
	}

	/**
	 * Prints a tab that needs the database tables.
	 *
	 * @param string $tab Tab.
	 * @return void
	 */
	private function render_tab( string $tab ): void {
		if ( 'settings' === $tab ) {
			$this->settings_screen()->render();
		} elseif ( 'images' === $tab ) {
			$this->render_images();
		} elseif ( 'log' === $tab && $this->log ) {
			$this->log->render();
		} else {
			$this->render_overview();
		}
	}

	/**
	 * Prints which provider is connected.
	 *
	 * @return void
	 */
	private function render_connection(): void {
		$settings = $this->settings->all();
		$ready    = $this->settings->can_process();
		$text     = __( 'Not connected', 'brain-alt-text' );
		if ( $ready ) {
			$text = $this->catalog->name( $settings['provider_id'] ) . ( '' === $settings['model_id'] ? '' : ' · ' . $settings['model_id'] );
		} elseif ( $this->settings->has_consent() ) {
			$text = __( 'Switched off', 'brain-alt-text' );
		}
		printf(
			'<a class="bat-connection%s" href="%s"><span class="screen-reader-text">%s</span> %s</a>',
			$ready ? ' is-ready' : '',
			esc_url( self::url( 'settings' ) ),
			esc_html__( 'AI provider:', 'brain-alt-text' ),
			esc_html( $text )
		);
	}

	/**
	 * Prints the dashboard. The script fills in the numbers and keeps them current.
	 *
	 * @return void
	 */
	private function render_overview(): void {
		if ( ! $this->settings->can_process() ) {
			$this->render_setup();
		}
		?>
		<noscript><p><?php esc_html_e( 'This page needs JavaScript.', 'brain-alt-text' ); ?></p></noscript>
		<div id="brain-alt-text-overview" hidden>
			<div class="bat-alert is-error" data-part="message" role="alert" hidden></div>
			<div class="bat-alert is-warning" data-part="problem" hidden></div>

			<section class="bat-card" aria-labelledby="bat-coverage-title">
				<div class="bat-coverage">
					<div class="bat-coverage-number">
						<h2 id="bat-coverage-title"><?php esc_html_e( 'Alt text coverage', 'brain-alt-text' ); ?></h2>
						<p class="bat-percent" data-part="percent"></p>
					</div>
					<div class="bat-coverage-detail">
						<div class="bat-bar" aria-hidden="true"><span data-part="bar"></span></div>
						<ul class="bat-legend">
							<li class="is-present"><a href="<?php echo esc_url( Media_Library::url( 'present' ) ); ?>"><strong data-part="present"></strong> <?php esc_html_e( 'have alt text', 'brain-alt-text' ); ?></a></li>
							<li class="is-missing"><a href="<?php echo esc_url( Media_Library::url( 'missing' ) ); ?>"><strong data-part="missing"></strong> <?php esc_html_e( 'are missing it', 'brain-alt-text' ); ?></a></li>
							<li class="is-marked"><a href="<?php echo esc_url( Media_Library::url( 'marked' ) ); ?>"><strong data-part="marked"></strong> <?php esc_html_e( 'need none', 'brain-alt-text' ); ?></a></li>
						</ul>
					</div>
				</div>

				<div class="bat-run">
					<div data-view="idle">
						<h3 data-part="idle-title"></h3>
						<p data-part="idle-text"></p>
						<p class="bat-actions">
							<button type="button" class="button button-primary" data-part="scan"><?php esc_html_e( 'Generate missing alt text', 'brain-alt-text' ); ?></button>
							<a class="button" data-part="browse" href="<?php echo esc_url( Media_Library::url( 'missing' ) ); ?>"><?php esc_html_e( 'Choose images myself', 'brain-alt-text' ); ?></a>
						</p>
						<p class="description" data-part="idle-hint"><?php esc_html_e( 'You see the number of images first. Nothing is sent until you confirm.', 'brain-alt-text' ); ?></p>
					</div>
					<div data-view="working">
						<h3 data-part="working-title"></h3>
						<progress max="100" value="0" aria-label="<?php esc_attr_e( 'Progress', 'brain-alt-text' ); ?>"></progress>
						<p data-part="working-text"></p>
						<p data-part="here" hidden><strong><?php esc_html_e( 'Keep this page open until it is done, because WP-Cron is switched off on this site.', 'brain-alt-text' ); ?></strong></p>
						<p data-part="late" hidden>
							<?php esc_html_e( 'The background work has not started. WP-Cron may be switched off, or the site has few visits. You can continue here, or set up a server job that does not need WP-Cron.', 'brain-alt-text' ); ?>
							<a href="<?php echo esc_url( self::url( 'settings' ) ); ?>#bat-server-job"><?php esc_html_e( 'Show me how', 'brain-alt-text' ); ?></a>
						</p>
						<p class="bat-actions">
							<button type="button" class="button button-primary" data-part="continue" hidden><?php esc_html_e( 'Continue now', 'brain-alt-text' ); ?></button>
							<button type="button" class="button" data-queue="pause"><?php esc_html_e( 'Pause', 'brain-alt-text' ); ?></button>
							<button type="button" class="button button-primary" data-queue="resume"><?php esc_html_e( 'Resume', 'brain-alt-text' ); ?></button>
							<button type="button" class="button" data-queue="cancel" data-confirm="<?php esc_attr_e( 'Stop and remove all waiting images? A request that is already on its way may still be billed.', 'brain-alt-text' ); ?>"><?php esc_html_e( 'Stop', 'brain-alt-text' ); ?></button>
						</p>
					</div>
					<div data-view="confirm">
						<h3 data-part="confirm-title" tabindex="-1"></h3>
						<ul class="ul-disc" data-part="confirm-list"></ul>
						<p data-part="blank" hidden><label><input type="checkbox" data-part="include-blank"> <span data-part="blank-label"></span></label></p>
						<p class="bat-actions">
							<button type="button" class="button button-primary" data-part="start"></button>
							<button type="button" class="button" data-part="not-now"><?php esc_html_e( 'Not now', 'brain-alt-text' ); ?></button>
						</p>
					</div>
				</div>
			</section>

			<section class="bat-tiles" aria-label="<?php esc_attr_e( 'Activity', 'brain-alt-text' ); ?>">
				<a class="bat-tile" data-tile="review" href="<?php echo esc_url( self::url( 'images' ) ); ?>"><strong data-part="review"></strong> <span><?php esc_html_e( 'suggestions to review', 'brain-alt-text' ); ?></span></a>
				<a class="bat-tile" data-tile="succeeded" href="<?php echo esc_url( self::url( 'images', array( 'status' => Job_Repository::SUCCEEDED ) ) ); ?>"><strong data-part="succeeded"></strong> <span><?php esc_html_e( 'saved in the last 30 days', 'brain-alt-text' ); ?></span></a>
				<div class="bat-tile" data-tile="failed"><a href="<?php echo esc_url( self::url( 'images', array( 'status' => Job_Repository::FAILED ) ) ); ?>"><strong data-part="failed"></strong> <span><?php esc_html_e( 'failed', 'brain-alt-text' ); ?></span></a>
					<button type="button" class="button-link" data-queue="retry-failed" data-confirm="<?php esc_attr_e( 'Try all failed images again? Your provider may bill each new request.', 'brain-alt-text' ); ?>"><?php esc_html_e( 'Try again', 'brain-alt-text' ); ?></button></div>
				<a class="bat-tile" href="<?php echo esc_url( self::url( 'log' ) ); ?>"><strong data-part="usage"></strong> <span><?php esc_html_e( 'requests today', 'brain-alt-text' ); ?></span></a>
			</section>

			<section class="bat-card" aria-labelledby="bat-guide-title">
				<h2 id="bat-guide-title"><?php esc_html_e( 'Where you can generate alt text', 'brain-alt-text' ); ?></h2>
				<dl class="bat-guide">
					<div><dt><?php esc_html_e( 'One image', 'brain-alt-text' ); ?></dt><dd><?php esc_html_e( 'Open it in the Media Library. The Generate button is below the alternative text field.', 'brain-alt-text' ); ?></dd></div>
					<div><dt><?php esc_html_e( 'Some images', 'brain-alt-text' ); ?></dt><dd>
						<?php
						printf(
							/* translators: %s: Link "list of images without alt text". */
							esc_html__( 'Use the Alt text column in the %s. To do several at once, tick them and choose the bulk action.', 'brain-alt-text' ),
							'<a href="' . esc_url( Media_Library::url( 'missing' ) ) . '">' . esc_html__( 'list of images without alt text', 'brain-alt-text' ) . '</a>'
						);
						?>
					</dd></div>
					<div><dt><?php esc_html_e( 'All images', 'brain-alt-text' ); ?></dt><dd><?php esc_html_e( 'Use the button at the top of this page.', 'brain-alt-text' ); ?></dd></div>
					<div><dt><?php esc_html_e( 'New uploads', 'brain-alt-text' ); ?></dt><dd>
						<span data-part="uploads"></span>
						<a href="<?php echo esc_url( self::url( 'settings' ) ); ?>#bat-automation"><?php esc_html_e( 'Change', 'brain-alt-text' ); ?></a>
					</dd></div>
				</dl>
			</section>
		</div>
		<?php
	}

	/**
	 * Prints the steps that are left before the first use.
	 *
	 * @return void
	 */
	private function render_setup(): void {
		$providers = array() !== $this->catalog->providers();
		$consent   = $this->settings->has_consent();
		$steps     = array(
			array( $providers, __( 'Add an AI provider', 'brain-alt-text' ), __( 'Install one under Settings > Connectors and enter your API key there.', 'brain-alt-text' ), admin_url( 'options-connectors.php' ), __( 'Open Connectors', 'brain-alt-text' ) ),
			array( $consent, __( 'Approve it for this site', 'brain-alt-text' ), __( 'Read what is sent and to whom, then agree. Nothing leaves your site before that.', 'brain-alt-text' ), self::url( 'settings' ), __( 'Choose and approve', 'brain-alt-text' ) ),
			array( false, $consent ? __( 'Switch processing on', 'brain-alt-text' ) : __( 'Generate your first alt text', 'brain-alt-text' ), $consent ? __( 'The provider is approved, but processing is switched off.', 'brain-alt-text' ) : __( 'Start with one image, then do the whole library.', 'brain-alt-text' ), $consent ? self::url( 'settings' ) : '', __( 'Open settings', 'brain-alt-text' ) ),
		);
		$current   = true;

		echo '<section class="bat-card" aria-labelledby="bat-setup-title"><h2 id="bat-setup-title">' . esc_html__( 'Set up in three steps', 'brain-alt-text' ) . '</h2><ol class="bat-steps">';
		foreach ( $steps as list( $done, $title, $text, $url, $button ) ) {
			$active  = ! $done && $current;
			$current = $current && $done;
			printf(
				'<li class="%s"%s><h3>%s%s</h3><p>%s</p>%s</li>',
				esc_attr( $done ? 'is-done' : ( $active ? 'is-current' : '' ) ),
				$active ? ' aria-current="step"' : '',
				esc_html( $title ),
				$done ? ' <span class="bat-badge is-good">' . esc_html__( 'Done', 'brain-alt-text' ) . '</span>' : '',
				esc_html( $text ),
				$active && '' !== $url ? '<p><a class="button button-primary" href="' . esc_url( $url ) . '">' . esc_html( $button ) . '</a></p>' : ''
			);
		}
		echo '</ol></section>';
	}

	/**
	 * Prints the list of images.
	 *
	 * @return void
	 */
	private function render_images(): void {
		if ( ! $this->table ) {
			return;
		}

		if ( ! $this->settings->can_process() ) {
			wp_admin_notice( __( 'Processing is switched off. You can dismiss or mark images, but not generate or save suggestions.', 'brain-alt-text' ), array( 'type' => 'info' ) );
		}
		echo '<div class="bat-intro"><h2>' . esc_html__( 'Review suggestions', 'brain-alt-text' ) . '</h2><p>' . esc_html__( 'Check the text, change it if needed, then save it. Nothing on this page is used on your site until you save it.', 'brain-alt-text' ) . '</p></div>';
		$this->table->views();
		$delay = $this->table->shows_waiting() ? $this->plugin->overview()->delay() : '';
		if ( '' !== $delay ) {
			printf( '<div class="bat-alert">%s <a href="%s">%s</a></div>', esc_html( $delay ), esc_url( self::url() ), esc_html__( 'Open the dashboard', 'brain-alt-text' ) );
		}
		echo '<div id="brain-alt-text-images">';
		$this->table->display();
		echo '</div>';
	}

	/**
	 * Current tab.
	 *
	 * @return string
	 */
	private function tab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Selects what is shown and changes nothing.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : '';

		return in_array( $tab, array( 'images', 'log', 'settings', 'support' ), true ) ? $tab : 'overview';
	}

	/**
	 * Settings tab.
	 *
	 * @return Settings_Screen
	 */
	private function settings_screen(): Settings_Screen {
		return new Settings_Screen( $this->settings, $this->catalog );
	}

	/**
	 * Log tab.
	 *
	 * @return Log_Screen
	 */
	private function log_screen(): Log_Screen {
		return new Log_Screen( $this->settings, $this->catalog, new Request_Log() );
	}
}
