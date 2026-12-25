<?php
/**
 * Settings tab.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

/**
 * Shows and saves the settings and the approval of a provider.
 *
 * The forms do not use register_setting(): its callback would run on every
 * change of the option, so submitted values and recorded consent could not be
 * told apart. Consent has its own form.
 *
 * @since 1.0.0
 */
class Settings_Screen {

	const SAVE    = 'brain_alt_text_save';
	const APPROVE = 'brain_alt_text_approve';
	const REVOKE  = 'brain_alt_text_revoke';

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param Settings         $settings Settings.
	 * @param Provider_Catalog $catalog  Providers.
	 */
	public function __construct( private Settings $settings, private Provider_Catalog $catalog ) {}

	/**
	 * Registers the form handlers.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function boot(): void {
		add_action( 'admin_post_' . self::SAVE, array( $this, 'save' ) );
		add_action( 'admin_post_' . self::APPROVE, array( $this, 'approve' ) );
		add_action( 'admin_post_' . self::REVOKE, array( $this, 'revoke' ) );
	}

	/**
	 * Saves the settings form.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function save(): void {
		$this->authorize( self::SAVE );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Checked in authorize(). Settings::update() sanitizes every known key and ignores all others.
		$input = isset( $_POST['settings'] ) && is_array( $_POST['settings'] ) ? wp_unslash( $_POST['settings'] ) : array();
		if ( isset( $input['max_input_kb'] ) && is_numeric( $input['max_input_kb'] ) ) {
			$input['max_input_bytes'] = (int) $input['max_input_kb'] * KB_IN_BYTES;
		}

		$had_consent = $this->settings->has_consent();
		$had_prices  = '' !== $this->settings->all()['price_input'] . $this->settings->all()['price_output'];
		$saved       = $this->settings->update( $input );

		$this->add_notice( __( 'Settings saved.', 'brain-alt-text' ), 'success' );
		if ( $had_consent && ! $this->settings->has_consent() ) {
			$this->add_notice( __( 'Processing is off, because you changed the provider or what is sent. Approve it again here.', 'brain-alt-text' ), 'warning' );
		}
		if ( $had_prices && '' === $saved['price_input'] . $saved['price_output'] && '' !== ( $input['price_input'] ?? '' ) . ( $input['price_output'] ?? '' ) ) {
			$this->add_notice( __( 'The prices were removed, because you chose another model. Enter the new ones to keep estimating the cost.', 'brain-alt-text' ), 'warning' );
		}
		foreach ( $this->adjusted_fields( $input, $saved ) as $label ) {
			/* translators: %s: Name of a setting. */
			$this->add_notice( sprintf( __( 'The value for "%s" was not valid and has been adjusted.', 'brain-alt-text' ), $label ), 'warning' );
		}

		$keys    = array_map( array( Vocabulary_Policy::class, 'comparison_key' ), $saved['prohibited_terms'] );
		$overlap = array_filter( $saved['preferred_terms'], static fn( string $term ): bool => in_array( Vocabulary_Policy::comparison_key( $term ), $keys, true ) );
		if ( $overlap ) {
			/* translators: %s: List of terms. */
			$this->add_notice( sprintf( __( 'These terms are both preferred and prohibited. They stay prohibited: %s', 'brain-alt-text' ), implode( ', ', $overlap ) ), 'warning' );
		}

		$this->redirect();
	}

	/**
	 * Records the approval of the provider and switches processing on.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function approve(): void {
		$this->authorize( self::APPROVE );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in authorize().
		$agreed   = isset( $_POST['agree'] );
		$provider = isset( $_POST['provider'] ) ? sanitize_text_field( wp_unslash( $_POST['provider'] ) ) : '';
		$titles   = isset( $_POST['titles'] ) && '1' === $_POST['titles'];
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( ! $agreed ) {
			$this->add_notice( __( 'Nothing was approved. Tick the box to approve the provider.', 'brain-alt-text' ), 'error' );
		} elseif ( ! isset( $this->catalog->providers()[ $provider ] ) ) {
			$this->add_notice( __( 'Choose a provider first.', 'brain-alt-text' ), 'error' );
		} elseif ( $titles !== $this->settings->all()['include_title_context'] ) {
			// The settings changed in another tab, so the text that was approved no longer applies.
			$this->add_notice( __( 'The settings changed meanwhile. Read the text again before you approve.', 'brain-alt-text' ), 'error' );
		} else {
			// The form names the provider the administrator chose there, so choosing and approving is one step.
			if ( $provider !== $this->settings->all()['provider_id'] ) {
				$this->settings->update(
					array(
						'provider_id' => $provider,
						'model_id'    => '',
					)
				);
			}
			if ( $this->settings->grant_consent( $provider ) ) {
				$this->settings->update( array( 'enabled' => true ) );
				$this->finish_approval( $provider );
			}
		}//end if

		$this->redirect();
	}

	/**
	 * Loads the models of the provider that was just approved and proposes a small one.
	 *
	 * @param string $provider Provider ID.
	 * @return void
	 */
	private function finish_approval( string $provider ): void {
		$name   = $this->catalog->name( $provider );
		$models = $this->catalog->models( $this->settings );
		if ( is_wp_error( $models ) ) {
			/* translators: %s: Provider name. */
			$this->add_notice( sprintf( __( '%s is approved, but its models could not be loaded. Check the API key under Settings > Connectors, then choose Refresh list.', 'brain-alt-text' ), $name ), 'warning' );
			return;
		}

		$small = array_filter( array_keys( $models ), static fn( $id ): bool => Provider_Catalog::is_small( (string) $id ) );
		if ( '' === $this->settings->all()['model_id'] && $small ) {
			$this->settings->update( array( 'model_id' => (string) reset( $small ) ) );
		}
		/* translators: %s: Provider name. */
		$this->add_notice( sprintf( __( '%s is connected. Nothing is generated until you start it or switch on new uploads.', 'brain-alt-text' ), $name ), 'success' );
	}

	/**
	 * Withdraws the approval.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function revoke(): void {
		$this->authorize( self::REVOKE );
		$this->settings->revoke_consent();
		$this->add_notice( __( 'The approval is withdrawn. Nothing more is sent.', 'brain-alt-text' ), 'success' );
		$this->redirect();
	}

	/**
	 * Prints the tab.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function render(): void {
		$settings = $this->settings->all();
		$consent  = $this->settings->has_consent();

		if ( ! $consent ) {
			$this->render_approval( $settings );
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="bat-settings">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE ); ?>">
			<?php
			wp_nonce_field( self::SAVE );

			if ( $consent ) {
				$this->open_card( 'connection', __( 'AI provider', 'brain-alt-text' ), __( 'The service that looks at your images and writes the text.', 'brain-alt-text' ) );
				$this->render_connection( $settings );
				$this->close_card();
			}

			$this->open_card( 'automation', __( 'Automation', 'brain-alt-text' ), __( 'What happens without a click.', 'brain-alt-text' ) );
			$this->toggle( 'auto_uploads', __( 'Generate alt text for new uploads', 'brain-alt-text' ), __( 'Runs in the background shortly after the upload.', 'brain-alt-text' ) );
			$this->choices(
				'apply_mode',
				__( 'When background text is ready', 'brain-alt-text' ),
				array(
					'auto_missing' => array( __( 'Save it automatically', 'brain-alt-text' ), __( 'Only where alt text is missing. Uncertain texts still wait for your review.', 'brain-alt-text' ) ),
					'review_all'   => array( __( 'Ask me first', 'brain-alt-text' ), __( 'Every text waits on the Review tab. Best for product images and labels.', 'brain-alt-text' ) ),
				)
			);
			$this->choices(
				'editors_can_generate',
				__( 'Who can generate alt text', 'brain-alt-text' ),
				array(
					'0' => array( __( 'Administrators only', 'brain-alt-text' ), __( 'Others can still write alt text by hand.', 'brain-alt-text' ) ),
					'1' => array( __( 'Everyone who can edit the image', 'brain-alt-text' ), __( 'Their requests count toward the limits below and may be billed.', 'brain-alt-text' ) ),
				)
			);
			$this->close_card();

			$this->open_card( 'server-job', __( 'Server job', 'brain-alt-text' ), __( 'Runs the background work without WP-Cron. Optional.', 'brain-alt-text' ) );
			$this->render_server_job();
			$this->close_card();

			$this->open_card( 'text', __( 'Language and length', 'brain-alt-text' ), __( 'How the text is written.', 'brain-alt-text' ) );
			$this->select( 'output_language', __( 'Language', 'brain-alt-text' ), $this->languages( $settings['output_language'] ) );
			echo '<div class="bat-row">';
			$this->number( 'target_length', __( 'Target length', 'brain-alt-text' ), __( 'About 125 characters suit most screen readers.', 'brain-alt-text' ), __( 'characters', 'brain-alt-text' ) );
			$this->number( 'max_length', __( 'Maximum length', 'brain-alt-text' ), __( 'Longer text goes to review.', 'brain-alt-text' ), __( 'characters', 'brain-alt-text' ) );
			echo '</div>';
			$this->close_card();

			$this->open_card( 'vocabulary', __( 'Brand and vocabulary', 'brain-alt-text' ), __( 'Help the AI use your names and words, and avoid others.', 'brain-alt-text' ) );
			$this->textarea( 'brand_context', __( 'About your business', 'brain-alt-text' ), __( 'Names and products the AI should know. Only facts, no advertising.', 'brain-alt-text' ), 4000, __( 'Example: We sell loose-leaf tea under the Meadow Cup brand.', 'brain-alt-text' ) );
			echo '<div class="bat-row">';
			$this->textarea( 'preferred_terms', __( 'Words to prefer', 'brain-alt-text' ), __( 'One per line. Used only when they fit the image.', 'brain-alt-text' ) );
			$this->textarea( 'prohibited_terms', __( 'Words to avoid', 'brain-alt-text' ), __( 'One per line. Text with one of them is never saved.', 'brain-alt-text' ) );
			echo '</div>';
			$this->select(
				'matching_mode',
				__( 'Find words to avoid', 'brain-alt-text' ),
				array(
					'' => array(
						Vocabulary_Policy::MODE_WORDS     => __( 'As whole words and phrases', 'brain-alt-text' ),
						Vocabulary_Policy::MODE_SUBSTRING => __( 'Also inside longer words', 'brain-alt-text' ),
					),
				),
				__( 'Upper and lower case, spaces and punctuation do not matter. Synonyms are not recognized.', 'brain-alt-text' )
			);
			$this->textarea( 'custom_instruction', __( 'Extra instructions', 'brain-alt-text' ), __( 'Added to the built-in rules. They cannot switch those off.', 'brain-alt-text' ), 4000 );
			$this->close_card();

			$this->open_card( 'limits', __( 'Limits', 'brain-alt-text' ), __( 'Protection against unexpected cost. Set a spending limit with your provider as well.', 'brain-alt-text' ) );
			echo '<div class="bat-row">';
			$this->number( 'max_requests_day', __( 'Requests per day', 'brain-alt-text' ), __( 'Also counts failed ones. A day starts at midnight UTC.', 'brain-alt-text' ), __( 'requests', 'brain-alt-text' ) );
			$this->number( 'max_requests_minute', __( 'Requests per minute', 'brain-alt-text' ), __( 'Lower it if your provider reports too many requests.', 'brain-alt-text' ), __( 'requests', 'brain-alt-text' ) );
			echo '</div>';
			$this->number( 'max_images_run', __( 'Images per bulk run', 'brain-alt-text' ), __( 'You can continue with the rest afterwards.', 'brain-alt-text' ), __( 'images', 'brain-alt-text' ) );
			$this->close_card();

			$this->open_card( 'log', __( 'Request log', 'brain-alt-text' ), __( 'What is kept about each request, and what it costs.', 'brain-alt-text' ) );
			$this->number( 'log_days', __( 'Delete entries after', 'brain-alt-text' ), __( 'Older entries are deleted automatically. Enter 0 to keep them until you empty the log.', 'brain-alt-text' ), __( 'days', 'brain-alt-text' ) );
			echo '<div class="bat-row">';
			$this->price( 'price_input', __( 'Price of 1 million input tokens', 'brain-alt-text' ), __( 'From the price list of your provider.', 'brain-alt-text' ) );
			$this->price( 'price_output', __( 'Price of 1 million output tokens', 'brain-alt-text' ), __( 'Leave both empty if you do not need an estimate.', 'brain-alt-text' ) );
			echo '</div>';
			echo '<p class="description bat-below">' . esc_html__( 'With both prices, the log estimates the cost of new requests. Your provider does not send the real cost, so its bill can differ. Changing the model removes the prices.', 'brain-alt-text' ) . '</p>';
			$this->close_card();

			$this->open_card( 'advanced', __( 'Advanced', 'brain-alt-text' ), __( 'The defaults fit most sites.', 'brain-alt-text' ) );
			list( , $min, $max ) = Settings::INTEGERS['max_input_bytes'];
			?>
			<details>
				<summary><?php esc_html_e( 'Show advanced settings', 'brain-alt-text' ); ?></summary>
				<div class="bat-fields">
					<?php
					echo '<div class="bat-row">';
					$this->number( 'max_attempts', __( 'Attempts per image', 'brain-alt-text' ), __( 'After temporary errors. Each attempt may be billed.', 'brain-alt-text' ), __( 'attempts', 'brain-alt-text' ) );
					$this->number_field( 'max_input_kb', __( 'Largest image copy', 'brain-alt-text' ), intdiv( $settings['max_input_bytes'], KB_IN_BYTES ), intdiv( $min, KB_IN_BYTES ), intdiv( $max, KB_IN_BYTES ), __( 'Limits the reduced copy that is sent, not your uploads.', 'brain-alt-text' ), 'KB' );
					echo '</div>';
					$this->toggle( 'include_title_context', __( 'Also send the title of the image', 'brain-alt-text' ), __( 'Sends more data, so you have to approve the provider again.', 'brain-alt-text' ) );
					$this->toggle( 'preserve_data_on_uninstall', __( 'Keep plugin data when the plugin is deleted', 'brain-alt-text' ), __( 'Settings, history, the log and marks. Alt text always stays in the Media Library.', 'brain-alt-text' ) );
					?>
					<div class="bat-field">
						<p class="bat-label"><?php esc_html_e( 'Instructions sent with each image', 'brain-alt-text' ); ?></p>
						<pre class="bat-prompt" tabindex="0"><?php echo esc_html( ( new Prompt_Builder() )->system_instruction( $settings ) . "\n\n" . ( new Prompt_Builder() )->request_text( $settings, Vocabulary_Policy::from_settings( $settings ) ) ); ?></pre>
					</div>
				</div>
			</details>
			<?php $this->close_card(); ?>

			<div class="bat-save">
				<?php submit_button( __( 'Save settings', 'brain-alt-text' ), 'primary', 'submit', false, array( 'id' => 'bat-save' ) ); ?>
				<span data-part="unsaved" role="status"></span>
			</div>
		</form>
		<?php
		if ( $consent ) {
			$this->open_form( self::REVOKE, 'bat-revoke' );
			echo '</form>';
		}
	}

	/**
	 * Prints the fields of an approved provider.
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @return void
	 */
	private function render_connection( array $settings ): void {
		$id   = $settings['provider_id'];
		$name = $this->catalog->name( $id );
		?>
		<div class="bat-connected">
			<div>
				<strong><?php echo esc_html( $name ); ?></strong> <span class="bat-badge is-good"><?php esc_html_e( 'Approved', 'brain-alt-text' ); ?></span>
				<p class="description">
					<?php
					/* translators: %s: Date. */
					echo esc_html( sprintf( __( 'Since %s. To use another provider, withdraw the approval first.', 'brain-alt-text' ), wp_date( get_option( 'date_format' ), $settings['consent_at'] ) ) );
					?>
				</p>
			</div>
			<button type="submit" form="bat-revoke" class="button" data-confirm="<?php esc_attr_e( 'Withdraw the approval? Generation stops at once. Your other settings stay.', 'brain-alt-text' ); ?>"><?php esc_html_e( 'Withdraw approval', 'brain-alt-text' ); ?></button>
		</div>
		<?php
		$this->toggle( 'enabled', __( 'Allow sending images to this provider', 'brain-alt-text' ), __( 'Switch off to stop all generation without losing the approval.', 'brain-alt-text' ) );
		$this->select( 'model_id', __( 'Model', 'brain-alt-text' ), $this->models( $id, $settings['model_id'] ), __( 'A small model is usually enough for alt text and costs less.', 'brain-alt-text' ) );
		if ( $this->settings->can_process() ) {
			printf( '<p class="bat-below"><button type="button" class="button-link" id="bat-load-models">%s</button> <span id="bat-models-message" role="status"></span></p>', esc_html__( 'Refresh list', 'brain-alt-text' ) );
		}
		$this->connectors_link();
	}

	/**
	 * Prints whether a server job runs, and the line that sets one up.
	 *
	 * @return void
	 */
	private function render_server_job(): void {
		$last = Server_Job::last_run();
		if ( Server_Job::is_active() ) {
			$badge = array( 'good', __( 'Running', 'brain-alt-text' ) );
		} else {
			$badge = $last > 0 ? array( 'missing', __( 'Stopped', 'brain-alt-text' ) ) : array( 'neutral', __( 'Not set up', 'brain-alt-text' ) );
		}
		if ( $last > 0 ) {
			/* translators: %s: Time span, for example "5 minutes". */
			$text = sprintf( __( 'Last run %s ago.', 'brain-alt-text' ), human_time_diff( $last ) );
		} else {
			$text = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON
				? __( 'WP-Cron is switched off on this site, so new uploads wait until you set up this job.', 'brain-alt-text' )
				: __( 'WP-Cron does the work when someone visits the site. Set up this job if your site has few visits or WP-Cron is switched off.', 'brain-alt-text' );
		}
		printf( '<p><span class="bat-badge is-%s">%s</span> %s</p>', esc_attr( $badge[0] ), esc_html( $badge[1] ), esc_html( $text ) );
		?>
		<div class="bat-field">
			<label class="bat-label" for="bat-crontab"><?php esc_html_e( 'Line for the crontab of your server', 'brain-alt-text' ); ?></label>
			<textarea id="bat-crontab" class="code" rows="2" readonly aria-describedby="bat-crontab-help"><?php echo esc_textarea( Server_Job::crontab() ); ?></textarea>
			<p class="description" id="bat-crontab-help"><?php esc_html_e( 'Needs WP-CLI on the server. Open the crontab with "crontab -e" and add this line, or enter the command in the cron section of your hosting. If the job does not start, use full paths, for example /usr/bin/php /usr/local/bin/wp instead of wp. The limits, Pause and all other settings apply as always.', 'brain-alt-text' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Options for the model field, small models first. Uses the list that was loaded last.
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider Provider ID.
	 * @param string $current  Chosen model.
	 * @return array<string, array<string, string>> Options by group.
	 */
	public function models( string $provider, string $current ): array {
		$known  = $this->catalog->known_models( $provider );
		$groups = array(
			''                                     => array( '' => __( 'Automatic: first model of the provider, which can be expensive', 'brain-alt-text' ) ),
			__( 'Small models', 'brain-alt-text' ) => array(),
			__( 'Other models', 'brain-alt-text' ) => array(),
		);
		if ( '' !== $current && ! isset( $known[ $current ] ) ) {
			/* translators: %s: Model ID. */
			$groups[''][ $current ] = array() === $known ? $current : sprintf( __( '%s (not in the list)', 'brain-alt-text' ), $current );
		}
		foreach ( $known as $id => $name ) {
			$groups[ Provider_Catalog::is_small( (string) $id ) ? __( 'Small models', 'brain-alt-text' ) : __( 'Other models', 'brain-alt-text' ) ][ $id ] = $name;
		}

		return array_filter( $groups );
	}

	/**
	 * Options for the language field.
	 *
	 * @param string $current Chosen language.
	 * @return array<string, array<string, string>> Options by group.
	 */
	private function languages( string $current ): array {
		// Languages name themselves, so this list is not translated. WordPress would have to ask WordPress.org for its own list.
		$names = array(
			'ar'    => 'العربية',
			'bg_BG' => 'Български',
			'bn_BD' => 'বাংলা',
			'cs_CZ' => 'Čeština',
			'da_DK' => 'Dansk',
			'de_DE' => 'Deutsch',
			'el'    => 'Ελληνικά',
			'en_GB' => 'English (UK)',
			'en_US' => 'English (US)',
			'es_ES' => 'Español',
			'es_MX' => 'Español (México)',
			'et'    => 'Eesti',
			'fa_IR' => 'فارسی',
			'fi'    => 'Suomi',
			'fr_FR' => 'Français',
			'fr_CA' => 'Français (Canada)',
			'he_IL' => 'עברית',
			'hi_IN' => 'हिन्दी',
			'hr'    => 'Hrvatski',
			'hu_HU' => 'Magyar',
			'id_ID' => 'Bahasa Indonesia',
			'it_IT' => 'Italiano',
			'ja'    => '日本語',
			'ko_KR' => '한국어',
			'lt_LT' => 'Lietuvių',
			'lv'    => 'Latviešu',
			'nb_NO' => 'Norsk bokmål',
			'nl_NL' => 'Nederlands',
			'pl_PL' => 'Polski',
			'pt_BR' => 'Português (Brasil)',
			'pt_PT' => 'Português',
			'ro_RO' => 'Română',
			'ru_RU' => 'Русский',
			'sk_SK' => 'Slovenčina',
			'sl_SI' => 'Slovenščina',
			'sr_RS' => 'Српски',
			'sv_SE' => 'Svenska',
			'th'    => 'ไทย',
			'tr_TR' => 'Türkçe',
			'uk'    => 'Українська',
			'ur'    => 'اردو',
			'vi'    => 'Tiếng Việt',
			'zh_CN' => '简体中文',
			'zh_TW' => '繁體中文',
		);
		foreach ( array( ...get_available_languages(), $current ) as $locale ) {
			if ( '' !== $locale && ! isset( $names[ $locale ] ) ) {
				$names[ $locale ] = class_exists( \Locale::class ) ? (string) \Locale::getDisplayName( $locale, $locale ) : $locale;
			}
		}
		$site = get_locale();

		return array(
			/* translators: %s: Language name. */
			''                                        => array( '' => sprintf( __( 'Same as this site: %s', 'brain-alt-text' ), $names[ $site ] ?? $site ) ),
			__( 'Other languages', 'brain-alt-text' ) => $names,
		);
	}

	/**
	 * Prints the card in which a provider is chosen and approved.
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @return void
	 */
	private function render_approval( array $settings ): void {
		$providers = $this->catalog->providers();
		$this->open_card( 'connection', __( 'Connect an AI provider', 'brain-alt-text' ), __( 'Nothing is sent before you approve it here.', 'brain-alt-text' ) );
		if ( array() === $providers ) {
			echo '<p>' . esc_html__( 'No AI provider is installed. Install one and enter your API key first, then come back.', 'brain-alt-text' ) . '</p>';
			printf( '<p><a class="button button-primary" href="%s">%s</a></p>', esc_url( admin_url( 'options-connectors.php' ) ), esc_html__( 'Open Connectors', 'brain-alt-text' ) );
			$this->close_card();
			return;
		}

		$selected = isset( $providers[ $settings['provider_id'] ] ) ? $settings['provider_id'] : (string) array_key_first( $providers );
		$this->open_form( self::APPROVE, 'bat-approve' );
		?>
			<input type="hidden" name="titles" value="<?php echo $settings['include_title_context'] ? '1' : '0'; ?>">
			<div class="bat-field">
				<label class="bat-label" for="bat-provider"><?php esc_html_e( 'Provider', 'brain-alt-text' ); ?></label>
				<select id="bat-provider" name="provider">
					<?php foreach ( $providers as $id => $name ) : ?>
						<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $selected, (string) $id ); ?>><?php echo esc_html( $name ); ?></option>
					<?php endforeach; ?>
				</select>
				<?php $this->connectors_link(); ?>
			</div>
			<div class="bat-disclosure">
				<h3><?php esc_html_e( 'What the provider receives for each image', 'brain-alt-text' ); ?></h3>
				<ul class="ul-disc">
					<li><?php esc_html_e( 'a reduced copy of the image, without camera and location data', 'brain-alt-text' ); ?></li>
					<li><?php esc_html_e( 'the language, business information, instructions and terms from this page', 'brain-alt-text' ); ?></li>
					<?php if ( $settings['include_title_context'] ) : ?>
						<li><?php esc_html_e( 'the title of the image', 'brain-alt-text' ); ?></li>
					<?php endif; ?>
				</ul>
				<p><?php esc_html_e( 'Images can show people or confidential content. The provider decides how long it keeps the data and may bill every request, also failed ones. Check its terms before you approve. The approval is valid for this site only, and you can withdraw it at any time.', 'brain-alt-text' ); ?></p>
				<p><label><input type="checkbox" name="agree" value="1" required>
					<?php
					printf(
						/* translators: %s: Provider name. */
						esc_html__( 'I approve sending this data to %s.', 'brain-alt-text' ),
						'<strong data-part="provider-name">' . esc_html( $providers[ $selected ] ) . '</strong>'
					);
					?>
				</label></p>
			</div>
		<?php
		echo '<p>';
		submit_button( __( 'Approve and connect', 'brain-alt-text' ), 'primary', 'submit', false, array( 'id' => 'bat-approve-submit' ) );
		echo '</p></form>';
		$this->close_card();
	}

	/**
	 * Opens a card: title and purpose on one side, fields on the other.
	 *
	 * @param string $id    Anchor.
	 * @param string $title Title.
	 * @param string $text  Purpose.
	 * @return void
	 */
	private function open_card( string $id, string $title, string $text ): void {
		printf(
			'<section class="bat-card bat-setting" id="bat-%1$s" aria-labelledby="bat-%1$s-title"><div class="bat-setting-head"><h2 id="bat-%1$s-title">%2$s</h2><p>%3$s</p></div><div class="bat-fields">',
			esc_attr( $id ),
			esc_html( $title ),
			esc_html( $text )
		);
	}

	/**
	 * Closes a card.
	 *
	 * @return void
	 */
	private function close_card(): void {
		echo '</div></section>';
	}

	/**
	 * Opens a small form with nonce.
	 *
	 * @param string $action Action.
	 * @param string $id     Element ID.
	 * @return void
	 */
	private function open_form( string $action, string $id ): void {
		printf( '<form method="post" action="%s" id="%s"><input type="hidden" name="action" value="%s">', esc_url( admin_url( 'admin-post.php' ) ), esc_attr( $id ), esc_attr( $action ) );
		// Without the ID WordPress gives to nonce fields, because the page has several.
		printf( '<input type="hidden" name="_wpnonce" value="%s">', esc_attr( wp_create_nonce( $action ) ) );
	}

	/**
	 * Prints a link to the core screen for provider credentials.
	 *
	 * @return void
	 */
	private function connectors_link(): void {
		printf( '<p class="description"><a href="%s">%s</a></p>', esc_url( admin_url( 'options-connectors.php' ) ), esc_html__( 'Manage API keys under Settings > Connectors', 'brain-alt-text' ) );
	}

	/**
	 * Prints a switch.
	 *
	 * @param string $key   Setting.
	 * @param string $label Label.
	 * @param string $help  Help text.
	 * @return void
	 */
	private function toggle( string $key, string $label, string $help ): void {
		// The hidden field submits "off", because browsers leave out unchecked boxes.
		printf(
			'<div class="bat-field bat-toggle"><input type="hidden" name="settings[%1$s]" value="0"><input type="checkbox" role="switch" id="bat-%1$s" name="settings[%1$s]" value="1" %2$s aria-describedby="bat-%1$s-help"><div><label class="bat-label" for="bat-%1$s">%3$s</label><p class="description" id="bat-%1$s-help">%4$s</p></div></div>',
			esc_attr( $key ),
			checked( $this->settings->all()[ $key ], true, false ),
			esc_html( $label ),
			esc_html( $help )
		);
	}

	/**
	 * Prints a small set of choices with an explanation for each.
	 *
	 * @param string                                   $key     Setting.
	 * @param string                                   $legend  Question.
	 * @param array<int|string, array{string, string}> $choices Label and explanation by value.
	 * @return void
	 */
	private function choices( string $key, string $legend, array $choices ): void {
		$current = $this->settings->all()[ $key ];
		$current = is_bool( $current ) ? (string) (int) $current : $current;
		echo '<fieldset class="bat-field"><legend class="bat-label">' . esc_html( $legend ) . '</legend><div class="bat-choices">';
		foreach ( $choices as $value => list( $label, $help ) ) {
			printf(
				'<label><input type="radio" name="settings[%1$s]" value="%2$s" %3$s><span><strong>%4$s</strong><span class="description">%5$s</span></span></label>',
				esc_attr( $key ),
				esc_attr( (string) $value ),
				checked( $current, (string) $value, false ),
				esc_html( $label ),
				esc_html( $help )
			);
		}
		echo '</div></fieldset>';
	}

	/**
	 * Prints a dropdown.
	 *
	 * @param string                               $key    Setting.
	 * @param string                               $label  Label.
	 * @param array<string, array<string, string>> $groups Options by group. An empty name means no group.
	 * @param string                               $help   Help text.
	 * @return void
	 */
	private function select( string $key, string $label, array $groups, string $help = '' ): void {
		$current = $this->settings->all()[ $key ];
		printf( '<div class="bat-field"><label class="bat-label" for="bat-%1$s">%2$s</label><select id="bat-%1$s" name="settings[%1$s]" aria-describedby="bat-%1$s-help">', esc_attr( $key ), esc_html( $label ) );
		foreach ( $groups as $group => $options ) {
			echo '' === $group ? '' : '<optgroup label="' . esc_attr( $group ) . '">';
			foreach ( $options as $value => $name ) {
				printf( '<option value="%s" %s>%s</option>', esc_attr( (string) $value ), selected( $current, (string) $value, false ), esc_html( $name ) );
			}
			echo '' === $group ? '' : '</optgroup>';
		}
		printf( '</select><p class="description" id="bat-%s-help">%s</p></div>', esc_attr( $key ), esc_html( $help ) );
	}

	/**
	 * Prints a number field for an integer setting.
	 *
	 * @param string $key   Setting.
	 * @param string $label Label.
	 * @param string $help  Help text.
	 * @param string $unit  Unit.
	 * @return void
	 */
	private function number( string $key, string $label, string $help, string $unit ): void {
		list( , $min, $max ) = Settings::INTEGERS[ $key ];
		$this->number_field( $key, $label, $this->settings->all()[ $key ], $min, $max, $help, $unit );
	}

	/**
	 * Prints a number field.
	 *
	 * @param string $key   Field name.
	 * @param string $label Label.
	 * @param int    $value Value.
	 * @param int    $min   Minimum.
	 * @param int    $max   Maximum.
	 * @param string $help  Help text.
	 * @param string $unit  Unit.
	 * @return void
	 */
	private function number_field( string $key, string $label, int $value, int $min, int $max, string $help, string $unit ): void {
		printf(
			'<div class="bat-field"><label class="bat-label" for="bat-%1$s">%2$s</label><span class="bat-number"><input type="number" id="bat-%1$s" name="settings[%1$s]" value="%3$d" min="%4$d" max="%5$d" aria-describedby="bat-%1$s-help"> %7$s</span><p class="description" id="bat-%1$s-help">%6$s</p></div>',
			esc_attr( $key ),
			esc_html( $label ),
			(int) $value,
			(int) $min,
			(int) $max,
			esc_html( $help ),
			esc_html( $unit )
		);
	}

	/**
	 * Prints a field for a price in dollars.
	 *
	 * @param string $key   Setting.
	 * @param string $label Label.
	 * @param string $help  Help text.
	 * @return void
	 */
	private function price( string $key, string $label, string $help ): void {
		printf(
			'<div class="bat-field"><label class="bat-label" for="bat-%1$s">%2$s</label><span class="bat-number">$ <input type="number" id="bat-%1$s" name="settings[%1$s]" value="%3$s" min="0" max="10000" step="any" aria-describedby="bat-%1$s-help"></span><p class="description" id="bat-%1$s-help">%4$s</p></div>',
			esc_attr( $key ),
			esc_html( $label ),
			esc_attr( $this->settings->all()[ $key ] ),
			esc_html( $help )
		);
	}

	/**
	 * Prints a multiline field.
	 *
	 * @param string $key         Setting.
	 * @param string $label       Label.
	 * @param string $help        Help text.
	 * @param int    $length      Longest text, or 0.
	 * @param string $placeholder Example.
	 * @return void
	 */
	private function textarea( string $key, string $label, string $help, int $length = 0, string $placeholder = '' ): void {
		$value = $this->settings->all()[ $key ];
		printf(
			'<div class="bat-field"><label class="bat-label" for="bat-%1$s">%2$s</label><textarea rows="4" id="bat-%1$s" name="settings[%1$s]" placeholder="%6$s" aria-describedby="bat-%1$s-help"%3$s>%4$s</textarea><p class="description" id="bat-%1$s-help">%5$s</p></div>',
			esc_attr( $key ),
			esc_html( $label ),
			$length > 0 ? ' maxlength="' . (int) $length . '"' : '',
			esc_textarea( is_array( $value ) ? implode( "\n", $value ) : $value ),
			esc_html( $help ),
			esc_attr( $placeholder )
		);
	}

	/**
	 * Labels of fields whose submitted value could not be used as it was.
	 *
	 * @param array<string, mixed> $input Submitted values.
	 * @param array<string, mixed> $saved Saved settings.
	 * @return string[]
	 */
	private function adjusted_fields( array $input, array $saved ): array {
		$labels = array(
			'model_id'            => __( 'Model', 'brain-alt-text' ),
			'output_language'     => __( 'Language', 'brain-alt-text' ),
			'target_length'       => __( 'Target length', 'brain-alt-text' ),
			'max_length'          => __( 'Maximum length', 'brain-alt-text' ),
			'max_requests_day'    => __( 'Requests per day', 'brain-alt-text' ),
			'max_requests_minute' => __( 'Requests per minute', 'brain-alt-text' ),
			'max_images_run'      => __( 'Images per bulk run', 'brain-alt-text' ),
			'max_attempts'        => __( 'Attempts per image', 'brain-alt-text' ),
			'max_input_bytes'     => __( 'Largest image copy', 'brain-alt-text' ),
			'log_days'            => __( 'Delete entries after', 'brain-alt-text' ),
		);

		return array_filter(
			$labels,
			static fn( string $key ): bool => isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) && trim( (string) $input[ $key ] ) !== (string) $saved[ $key ],
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * Ends the request unless an administrator sent this form.
	 *
	 * @param string $action Action.
	 * @return void
	 */
	private function authorize( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'brain-alt-text' ), 403 );
		}
		check_admin_referer( $action );
	}

	/**
	 * Adds a notice for the next page.
	 *
	 * @param string $message Message.
	 * @param string $type    Notice type.
	 * @return void
	 */
	private function add_notice( string $message, string $type ): void {
		add_settings_error( 'brain_alt_text', 'brain_alt_text_' . count( get_settings_errors( 'brain_alt_text' ) ), esc_html( $message ), $type );
	}

	/**
	 * Returns to the tab and shows the notices there.
	 *
	 * @return never
	 */
	private function redirect(): never {
		set_transient( 'settings_errors', get_settings_errors(), 30 );
		wp_safe_redirect( Admin_Page::url( 'settings', array( 'settings-updated' => 'true' ) ) );
		exit;
	}
}
