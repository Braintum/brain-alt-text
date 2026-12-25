<?php
/**
 * Media > Brain Alt Text.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

/**
 * Overview, image list and settings in one page with three tabs.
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
			__( 'This site stores the status of each processed image, the name of the service and model, and suggested text until someone reviews it. Finished entries are deleted after 30 days, except the note that someone rejected or removed a text.', 'brain-alt-text' ),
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
	 * @param string $tab  Tab: overview, images or settings.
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
	 * Creates the image list before output starts, because it registers its columns with the screen.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function prepare(): void {
		if ( 'images' === $this->tab() && Installer::maybe_install() ) {
			$this->table = new Job_List_Table( $this->jobs, $this->catalog );
			$this->table->prepare_items();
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

		self::enqueue_assets();
		if ( 'overview' === $this->tab() ) {
			wp_enqueue_media();
			$status = Installer::maybe_install() ? $this->plugin->overview()->get() : null;
			wp_add_inline_script( 'brain-alt-text-admin', 'window.brainAltTextStatus = ' . wp_json_encode( $status, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES ) . ';', 'before' );
		}
	}

	/**
	 * Loads the shared script and style.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function enqueue_assets(): void {
		$url = plugin_dir_url( BRAIN_ALT_TEXT_FILE );
		wp_enqueue_style( 'brain-alt-text-admin', $url . 'assets/admin.css', array(), BRAIN_ALT_TEXT_VERSION );
		wp_enqueue_script( 'brain-alt-text-admin', $url . 'assets/admin.js', array( 'wp-api-fetch', 'wp-i18n', 'wp-a11y' ), BRAIN_ALT_TEXT_VERSION, array( 'in_footer' => true ) );
		wp_set_script_translations( 'brain-alt-text-admin', 'brain-alt-text' );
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
			'overview' => __( 'Overview', 'brain-alt-text' ),
			'images'   => __( 'Images', 'brain-alt-text' ),
			'settings' => __( 'Settings', 'brain-alt-text' ),
		);

		echo '<div class="wrap brain-alt-text"><h1>' . esc_html__( 'Brain Alt Text', 'brain-alt-text' ) . '</h1>';
		echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'Sections', 'brain-alt-text' ) . '">';
		foreach ( $tabs as $tab => $label ) {
			printf(
				'<a href="%s" class="nav-tab%s"%s>%s</a>',
				esc_url( self::url( $tab ) ),
				$tab === $current ? ' nav-tab-active' : '',
				$tab === $current ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
		settings_errors();

		if ( ! Installer::is_installed() ) {
			wp_admin_notice( __( 'The database tables of Brain Alt Text could not be created.', 'brain-alt-text' ), array( 'type' => 'error' ) );
		} elseif ( 'settings' === $current ) {
			$this->settings_screen()->render();
		} elseif ( 'images' === $current ) {
			$this->render_images();
		} else {
			$this->render_overview();
		}
		echo '</div>';
	}

	/**
	 * Prints the overview. The script fills in the numbers and keeps them current.
	 *
	 * @return void
	 */
	private function render_overview(): void {
		$allowed = $this->settings->can_process();
		if ( ! $allowed ) {
			wp_admin_notice(
				sprintf(
					/* translators: %s: Link to the settings. */
					__( 'Nothing is sent to an AI provider yet. %s', 'brain-alt-text' ),
					'<a href="' . esc_url( self::url( 'settings' ) ) . '">' . __( 'Choose and approve a provider', 'brain-alt-text' ) . '</a>'
				),
				array( 'type' => 'info' )
			);
		}
		?>
		<noscript><p><?php esc_html_e( 'This page needs JavaScript.', 'brain-alt-text' ); ?></p></noscript>
		<div id="brain-alt-text-overview" hidden>
			<div class="brain-alt-text-message" data-part="message" role="status"></div>

			<h2><?php esc_html_e( 'Status', 'brain-alt-text' ); ?></h2>
			<p data-part="state"></p>
			<p data-part="late" hidden>
				<?php esc_html_e( 'Background work is late. WordPress starts it when someone visits the site. On quiet sites, or when WP-Cron is disabled, let the server run "wp cron event run --due-now" every minute.', 'brain-alt-text' ); ?>
			</p>
			<table class="widefat striped brain-alt-text-counts">
				<caption class="screen-reader-text"><?php esc_html_e( 'Images by status', 'brain-alt-text' ); ?></caption>
				<tbody data-part="counts"></tbody>
			</table>
			<p>
				<button type="button" class="button" data-queue="pause" hidden><?php esc_html_e( 'Pause', 'brain-alt-text' ); ?></button>
				<button type="button" class="button button-primary" data-queue="resume" hidden><?php esc_html_e( 'Resume', 'brain-alt-text' ); ?></button>
				<button type="button" class="button" data-queue="cancel" hidden data-confirm="<?php esc_attr_e( 'Cancel all waiting images? A request that is already on its way may still be billed.', 'brain-alt-text' ); ?>"><?php esc_html_e( 'Cancel waiting images', 'brain-alt-text' ); ?></button>
				<button type="button" class="button" data-queue="retry-failed" hidden data-confirm="<?php esc_attr_e( 'Try all failed images again? Your provider may bill each new request.', 'brain-alt-text' ); ?>"><?php esc_html_e( 'Retry failed images', 'brain-alt-text' ); ?></button>
			</p>

			<h2><?php esc_html_e( 'Existing images', 'brain-alt-text' ); ?></h2>
			<p><?php esc_html_e( 'First count the images without alt text. Counting is free and sends nothing. You then decide whether to start.', 'brain-alt-text' ); ?></p>
			<div data-part="progress" hidden>
				<label for="brain-alt-text-progress" data-part="progress-label"></label><br>
				<progress id="brain-alt-text-progress" max="100" value="0"></progress>
			</div>
			<div data-part="result"></div>
			<p>
				<button type="button" class="button button-primary" data-part="start" hidden></button>
			</p>
			<p data-part="scan">
				<label><input type="checkbox" id="brain-alt-text-blank"> <?php esc_html_e( 'Also include images with an empty alt text. It may be empty on purpose, because the image is decorative.', 'brain-alt-text' ); ?></label><br><br>
				<button type="button" class="button"><?php esc_html_e( 'Count images without alt text', 'brain-alt-text' ); ?></button>
			</p>

			<?php if ( $allowed ) : ?>
			<h2><?php esc_html_e( 'Try one image', 'brain-alt-text' ); ?></h2>
			<p><?php esc_html_e( 'Sends the image you choose to your AI provider and shows the suggestion. This counts toward the daily limit, may be billed, and does not change the image.', 'brain-alt-text' ); ?></p>
			<p><button type="button" class="button" data-part="try"><?php esc_html_e( 'Choose an image and generate', 'brain-alt-text' ); ?></button></p>
			<div data-part="try-result"></div>
			<p data-part="try-link" hidden><a href="<?php echo esc_url( self::url( 'images' ) ); ?>"><?php esc_html_e( 'Edit or save it in the review list', 'brain-alt-text' ); ?></a></p>
			<?php endif; ?>
		</div>
		<?php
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
		echo '<h2 class="screen-reader-text">' . esc_html__( 'Images', 'brain-alt-text' ) . '</h2>';
		$this->table->views();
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

		return in_array( $tab, array( 'images', 'settings' ), true ) ? $tab : 'overview';
	}

	/**
	 * Settings tab.
	 *
	 * @return Settings_Screen
	 */
	private function settings_screen(): Settings_Screen {
		return new Settings_Screen( $this->settings, $this->catalog );
	}
}
