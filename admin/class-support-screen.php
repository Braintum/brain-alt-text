<?php
/**
 * Support tab.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

/**
 * Shows how to get help, and technical details to copy into a request.
 *
 * Nothing is sent from here. People copy the details and send them on their own.
 *
 * @since 1.0.0
 */
class Support_Screen {

	const URL   = 'https://www.braintum.com/support/';
	const EMAIL = 'support@braintum.com';

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param Settings       $settings Settings.
	 * @param Job_Repository $jobs     Job queue.
	 */
	public function __construct( private Settings $settings, private Job_Repository $jobs ) {}

	/**
	 * Prints the tab.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function render(): void {
		?>
		<section class="bat-card bat-setting" aria-labelledby="bat-contact-title">
			<div class="bat-setting-head">
				<h2 id="bat-contact-title"><?php esc_html_e( 'Get help', 'brain-alt-text' ); ?></h2>
				<p><?php esc_html_e( 'Questions, problems and ideas are welcome.', 'brain-alt-text' ); ?></p>
			</div>
			<div class="bat-fields">
				<p><?php esc_html_e( 'Write to us on the support page or by email. Say what you did, what you expected and what happened instead.', 'brain-alt-text' ); ?></p>
				<p class="bat-actions">
					<a class="button button-primary" href="<?php echo esc_url( self::URL ); ?>"><?php esc_html_e( 'Open the support page', 'brain-alt-text' ); ?></a>
				</p>
				<p>
					<?php
					printf(
						/* translators: %s: Email address. */
						esc_html__( 'Email: %s', 'brain-alt-text' ),
						'<a href="' . esc_url( 'mailto:' . self::EMAIL ) . '">' . esc_html( self::EMAIL ) . '</a>'
					);
					?>
				</p>
			</div>
		</section>

		<section class="bat-card bat-setting" aria-labelledby="bat-details-title">
			<div class="bat-setting-head">
				<h2 id="bat-details-title"><?php esc_html_e( 'Technical details', 'brain-alt-text' ); ?></h2>
				<p><?php esc_html_e( 'Add them to your message, so we can help faster.', 'brain-alt-text' ); ?></p>
			</div>
			<div class="bat-fields" id="bat-support-details">
				<div class="bat-field">
					<label class="bat-label" for="bat-details"><?php esc_html_e( 'Details of this site', 'brain-alt-text' ); ?></label>
					<textarea id="bat-details" class="code" rows="12" readonly aria-describedby="bat-details-help"><?php echo esc_textarea( $this->details() ); ?></textarea>
					<p class="description" id="bat-details-help"><?php esc_html_e( 'Contains no address of your site, no API key, no images and no texts. Nothing is sent until you send it yourself.', 'brain-alt-text' ); ?></p>
				</div>
				<p class="bat-actions">
					<button type="button" class="button"><?php esc_html_e( 'Copy details', 'brain-alt-text' ); ?></button>
					<span role="status"></span>
				</p>
			</div>
		</section>
		<?php
	}

	/**
	 * Technical details in English, because the support team reads them.
	 *
	 * @return string
	 */
	private function details(): string {
		$settings = $this->settings->all();
		$last_run = Server_Job::last_run();
		$libs     = array_filter( array( 'gd', 'imagick' ), 'extension_loaded' );
		$lines    = array(
			'Brain Alt Text' => BRAIN_ALT_TEXT_VERSION,
			'WordPress'      => get_bloginfo( 'version' ) . ( is_multisite() ? ' (multisite)' : '' ),
			'PHP'            => PHP_VERSION,
			'Image library'  => $libs ? implode( ', ', $libs ) : 'none',
			'AI provider'    => '' === $settings['provider_id'] ? 'none' : $settings['provider_id'],
			'Model'          => '' === $settings['model_id'] ? 'none' : $settings['model_id'],
			'Processing'     => $this->settings->can_process() ? 'on' : ( $this->settings->has_consent() ? 'switched off' : 'not approved' ),
			'New uploads'    => $settings['auto_uploads'] ? 'on' : 'off',
			'WP-Cron'        => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? 'disabled' : 'enabled',
			'Server job'     => $last_run ? 'last run ' . gmdate( 'Y-m-d H:i', $last_run ) . ' UTC' : 'never ran',
			'Images'         => 'database tables are missing',
		);
		if ( Installer::is_installed() ) {
			$counts          = $this->jobs->counts();
			$waiting         = array_sum( array_intersect_key( $counts, array_flip( Job_Repository::ACTIVE ) ) );
			$lines['Images'] = sprintf( '%d waiting, %d to review, %d failed', $waiting, $counts[ Job_Repository::REVIEW ], $counts[ Job_Repository::FAILED ] );
		}

		$text = '';
		foreach ( $lines as $label => $value ) {
			$text .= "$label: $value\n";
		}

		return rtrim( $text );
	}
}
