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
		$saved       = $this->settings->update( $input );

		$this->add_notice( __( 'Settings saved.', 'brain-alt-text' ), 'success' );
		if ( $had_consent && ! $this->settings->has_consent() ) {
			$this->add_notice( __( 'Processing is off, because you changed the provider or what is sent. Approve it again below.', 'brain-alt-text' ), 'warning' );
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
		} elseif ( $titles !== $this->settings->all()['include_title_context'] || ! $this->settings->grant_consent( $provider ) ) {
			// The settings changed in another tab, so the text that was approved no longer applies.
			$this->add_notice( __( 'The settings changed meanwhile. Read the text again before you approve.', 'brain-alt-text' ), 'error' );
		} else {
			$this->settings->update( array( 'enabled' => true ) );
			/* translators: %s: Provider name. */
			$this->add_notice( sprintf( __( '%s is approved and processing is on. Nothing is generated until you start it or switch on new uploads.', 'brain-alt-text' ), $this->catalog->name( $provider ) ), 'success' );
		}

		$this->redirect();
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
		$settings  = $this->settings->all();
		$providers = $this->catalog->providers();

		$this->render_approval( $settings, $providers );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE ); ?>">
			<?php wp_nonce_field( self::SAVE ); ?>

			<h2><?php esc_html_e( 'AI provider', 'brain-alt-text' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="bat-provider"><?php esc_html_e( 'Provider', 'brain-alt-text' ); ?></label></th>
					<td>
						<select id="bat-provider" name="settings[provider_id]" aria-describedby="bat-provider-help">
							<option value=""><?php esc_html_e( 'None', 'brain-alt-text' ); ?></option>
							<?php foreach ( $providers as $id => $name ) : ?>
								<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $settings['provider_id'], $id ); ?>><?php echo esc_html( $name ); ?></option>
							<?php endforeach; ?>
							<?php if ( '' !== $settings['provider_id'] && ! isset( $providers[ $settings['provider_id'] ] ) ) : ?>
								<option value="<?php echo esc_attr( $settings['provider_id'] ); ?>" selected>
									<?php
									/* translators: %s: Provider ID. */
									echo esc_html( sprintf( __( '%s (not installed)', 'brain-alt-text' ), $settings['provider_id'] ) );
									?>
								</option>
							<?php endif; ?>
						</select>
						<p class="description" id="bat-provider-help"><?php esc_html_e( 'Only this provider is ever used. Another choice needs a new approval.', 'brain-alt-text' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="bat-model"><?php esc_html_e( 'Model', 'brain-alt-text' ); ?></label></th>
					<td>
						<input type="text" class="regular-text" id="bat-model" name="settings[model_id]" value="<?php echo esc_attr( $settings['model_id'] ); ?>" list="bat-models" autocomplete="off" aria-describedby="bat-model-help">
						<datalist id="bat-models"></datalist>
						<?php if ( $this->settings->can_process() ) : ?>
							<button type="button" class="button" id="bat-load-models"><?php esc_html_e( 'Load models', 'brain-alt-text' ); ?></button>
							<span id="bat-models-message" role="status"></span>
						<?php endif; ?>
						<p class="description" id="bat-model-help"><?php esc_html_e( 'A small model is usually enough and costs less. Leave empty to use the first model in the list of the provider, which can be a large and expensive one. If a named model is not available, nothing is generated.', 'brain-alt-text' ); ?></p>
					</td>
				</tr>
				<?php
				if ( $this->settings->has_consent() ) {
					$this->checkbox( 'enabled', __( 'Processing', 'brain-alt-text' ), __( 'Allow this site to send images to the approved provider', 'brain-alt-text' ) );
				}
				?>
			</table>

			<h2><?php esc_html_e( 'Automation', 'brain-alt-text' ); ?></h2>
			<table class="form-table" role="presentation">
				<?php $this->checkbox( 'auto_uploads', __( 'New uploads', 'brain-alt-text' ), __( 'Generate alt text for new images', 'brain-alt-text' ), __( 'Images are processed in the background shortly after the upload.', 'brain-alt-text' ) ); ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Saving', 'brain-alt-text' ); ?></th>
					<td>
						<fieldset>
							<legend class="screen-reader-text"><?php esc_html_e( 'Saving', 'brain-alt-text' ); ?></legend>
							<label><input type="radio" name="settings[apply_mode]" value="auto_missing" <?php checked( $settings['apply_mode'], 'auto_missing' ); ?>> <?php esc_html_e( 'Save checked text automatically where alt text is missing', 'brain-alt-text' ); ?></label><br>
							<label><input type="radio" name="settings[apply_mode]" value="review_all" <?php checked( $settings['apply_mode'], 'review_all' ); ?>> <?php esc_html_e( 'Let me review every suggestion', 'brain-alt-text' ); ?></label>
							<p class="description"><?php esc_html_e( 'Existing alt text is never replaced automatically. AI text can be wrong, so review product images and labels.', 'brain-alt-text' ); ?></p>
						</fieldset>
					</td>
				</tr>
				<?php $this->checkbox( 'editors_can_generate', __( 'Other users', 'brain-alt-text' ), __( 'Users who can edit an image may ask for a suggestion', 'brain-alt-text' ), __( 'Otherwise only administrators can start paid requests.', 'brain-alt-text' ) ); ?>
			</table>

			<h2><?php esc_html_e( 'Language and vocabulary', 'brain-alt-text' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="bat-language"><?php esc_html_e( 'Language', 'brain-alt-text' ); ?></label></th>
					<td>
						<input type="text" id="bat-language" name="settings[output_language]" value="<?php echo esc_attr( $settings['output_language'] ); ?>" placeholder="<?php echo esc_attr( get_locale() ); ?>" list="bat-languages" aria-describedby="bat-language-help">
						<datalist id="bat-languages">
							<?php foreach ( array_unique( array_merge( array( 'en_US' ), get_available_languages() ) ) as $locale ) : ?>
								<option value="<?php echo esc_attr( $locale ); ?>"></option>
							<?php endforeach; ?>
						</datalist>
						<p class="description" id="bat-language-help"><?php esc_html_e( 'A language code such as de_DE. Leave empty to use the site language.', 'brain-alt-text' ); ?></p>
					</td>
				</tr>
				<?php
				$this->textarea( 'brand_context', __( 'About your business', 'brain-alt-text' ), __( 'Names and products the model should know. Only facts, no advertising.', 'brain-alt-text' ), 4000 );
				$this->textarea( 'custom_instruction', __( 'Extra instructions', 'brain-alt-text' ), __( 'Added to the fixed rules below. It cannot switch them off.', 'brain-alt-text' ), 4000 );
				$this->textarea( 'preferred_terms', __( 'Preferred terms', 'brain-alt-text' ), __( 'One per line. Used only when they fit the image.', 'brain-alt-text' ) );
				$this->textarea( 'prohibited_terms', __( 'Prohibited terms', 'brain-alt-text' ), __( 'One per line. Text with one of these terms is never saved. Case, spaces and punctuation do not matter. Synonyms are not recognized.', 'brain-alt-text' ) );
				?>
				<tr>
					<th scope="row"><label for="bat-matching"><?php esc_html_e( 'Prohibited terms match', 'brain-alt-text' ); ?></label></th>
					<td>
						<select id="bat-matching" name="settings[matching_mode]">
							<option value="<?php echo esc_attr( Vocabulary_Policy::MODE_WORDS ); ?>" <?php selected( $settings['matching_mode'], Vocabulary_Policy::MODE_WORDS ); ?>><?php esc_html_e( 'Whole words and phrases', 'brain-alt-text' ); ?></option>
							<option value="<?php echo esc_attr( Vocabulary_Policy::MODE_SUBSTRING ); ?>" <?php selected( $settings['matching_mode'], Vocabulary_Policy::MODE_SUBSTRING ); ?>><?php esc_html_e( 'Also inside longer words', 'brain-alt-text' ); ?></option>
						</select>
					</td>
				</tr>
				<?php
				$this->number( 'target_length', __( 'Target length', 'brain-alt-text' ), __( 'Characters the model should aim for.', 'brain-alt-text' ) );
				$this->number( 'max_length', __( 'Maximum length', 'brain-alt-text' ), __( 'Longer text goes to review.', 'brain-alt-text' ) );
				$this->checkbox( 'include_title_context', __( 'Image titles', 'brain-alt-text' ), __( 'Also send the title of the image', 'brain-alt-text' ), __( 'Sends more data, so it needs a new approval.', 'brain-alt-text' ) );
				?>
			</table>
			<details>
				<summary><?php esc_html_e( 'Show the full instructions sent with each image', 'brain-alt-text' ); ?></summary>
				<pre class="brain-alt-text-prompt"><?php echo esc_html( ( new Prompt_Builder() )->system_instruction( $settings ) . "\n\n" . ( new Prompt_Builder() )->request_text( $settings, Vocabulary_Policy::from_settings( $settings ) ) ); ?></pre>
			</details>

			<h2><?php esc_html_e( 'Limits', 'brain-alt-text' ); ?></h2>
			<table class="form-table" role="presentation">
				<?php
				$this->number( 'max_requests_day', __( 'Requests per day', 'brain-alt-text' ), __( 'Counts every request, also failed ones. Days start at midnight UTC. This is not a spending limit; set that with your provider.', 'brain-alt-text' ) );
				$this->number( 'max_requests_minute', __( 'Requests per minute', 'brain-alt-text' ) );
				$this->number( 'max_images_run', __( 'Images per library run', 'brain-alt-text' ), __( 'You can continue with the rest afterwards.', 'brain-alt-text' ) );
				$this->number( 'max_attempts', __( 'Attempts per image', 'brain-alt-text' ), __( 'Used after temporary errors. Each attempt may be billed.', 'brain-alt-text' ) );
				list( , $min, $max ) = Settings::INTEGERS['max_input_bytes'];
				$this->number_field( 'max_input_kb', __( 'Largest image copy (KB)', 'brain-alt-text' ), intdiv( $settings['max_input_bytes'], KB_IN_BYTES ), intdiv( $min, KB_IN_BYTES ), intdiv( $max, KB_IN_BYTES ), __( 'Limits the reduced copy that is sent, not your uploads.', 'brain-alt-text' ) );
				?>
			</table>

			<h2><?php esc_html_e( 'Uninstall', 'brain-alt-text' ); ?></h2>
			<table class="form-table" role="presentation">
				<?php $this->checkbox( 'preserve_data_on_uninstall', __( 'Plugin data', 'brain-alt-text' ), __( 'Keep settings, history and marks when the plugin is deleted', 'brain-alt-text' ), __( 'Alt text always stays in the Media Library.', 'brain-alt-text' ) ); ?>
			</table>
			<?php submit_button(); ?>
		</form>
		<?php
	}

	/**
	 * Prints the approval section.
	 *
	 * @param array<string, mixed>  $settings  Settings.
	 * @param array<string, string> $providers Providers.
	 * @return void
	 */
	private function render_approval( array $settings, array $providers ): void {
		$id   = $settings['provider_id'];
		$name = $providers[ $id ] ?? $id;

		echo '<h2>' . esc_html__( 'Approval', 'brain-alt-text' ) . '</h2>';
		if ( array() === $providers ) {
			echo '<p>' . esc_html__( 'No AI provider is installed. Install and connect one first.', 'brain-alt-text' ) . '</p>';
			$this->connectors_link();
			return;
		}
		if ( '' === $id ) {
			echo '<p>' . esc_html__( 'Choose a provider below and save. You can then read what is sent and approve it. Nothing is sent before that.', 'brain-alt-text' ) . '</p>';
			$this->connectors_link();
			return;
		}
		if ( $this->settings->has_consent() ) {
			/* translators: 1: Provider name, 2: Date. */
			echo '<p>' . esc_html( sprintf( __( '%1$s was approved on %2$s.', 'brain-alt-text' ), $name, wp_date( get_option( 'date_format' ), $settings['consent_at'] ) ) ) . '</p>';
			$this->open_form( self::REVOKE );
			submit_button( __( 'Withdraw approval', 'brain-alt-text' ), 'secondary', 'submit', false );
			echo '</form>';
			return;
		}

		$this->open_form( self::APPROVE );
		?>
			<input type="hidden" name="provider" value="<?php echo esc_attr( $id ); ?>">
			<input type="hidden" name="titles" value="<?php echo $settings['include_title_context'] ? '1' : '0'; ?>">
			<p>
				<?php
				/* translators: %s: Provider name. */
				echo esc_html( sprintf( __( 'To suggest alt text, this site sends the following to %s for each image:', 'brain-alt-text' ), $name ) );
				?>
			</p>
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
				/* translators: %s: Provider name. */
				echo esc_html( sprintf( __( 'I approve sending this data to %s.', 'brain-alt-text' ), $name ) );
				?>
			</label></p>
		<?php
		submit_button( __( 'Approve and switch on', 'brain-alt-text' ), 'primary', 'submit', false );
		echo '</form>';
		$this->connectors_link();
	}

	/**
	 * Opens a small form with nonce.
	 *
	 * @param string $action Action.
	 * @return void
	 */
	private function open_form( string $action ): void {
		printf( '<form method="post" action="%s"><input type="hidden" name="action" value="%s">', esc_url( admin_url( 'admin-post.php' ) ), esc_attr( $action ) );
		wp_nonce_field( $action );
	}

	/**
	 * Prints a link to the core screen for provider credentials.
	 *
	 * @return void
	 */
	private function connectors_link(): void {
		printf( '<p><a href="%s">%s</a></p>', esc_url( admin_url( 'options-connectors.php' ) ), esc_html__( 'Manage providers under Settings > Connectors', 'brain-alt-text' ) );
	}

	/**
	 * Prints a checkbox row.
	 *
	 * @param string $key     Setting.
	 * @param string $heading Row heading.
	 * @param string $label   Label.
	 * @param string $help    Help text.
	 * @return void
	 */
	private function checkbox( string $key, string $heading, string $label, string $help = '' ): void {
		// The hidden field submits "off", because browsers leave out unchecked boxes.
		printf(
			'<tr><th scope="row">%1$s</th><td><input type="hidden" name="settings[%2$s]" value="0"><label><input type="checkbox" name="settings[%2$s]" value="1" %3$s aria-describedby="bat-%2$s-help"> %4$s</label><p class="description" id="bat-%2$s-help">%5$s</p></td></tr>',
			esc_html( $heading ),
			esc_attr( $key ),
			checked( $this->settings->all()[ $key ], true, false ),
			esc_html( $label ),
			esc_html( $help )
		);
	}

	/**
	 * Prints a number row for an integer setting.
	 *
	 * @param string $key   Setting.
	 * @param string $label Label.
	 * @param string $help  Help text.
	 * @return void
	 */
	private function number( string $key, string $label, string $help = '' ): void {
		list( , $min, $max ) = Settings::INTEGERS[ $key ];
		$this->number_field( $key, $label, $this->settings->all()[ $key ], $min, $max, $help );
	}

	/**
	 * Prints a number row.
	 *
	 * @param string $key   Field name.
	 * @param string $label Label.
	 * @param int    $value Value.
	 * @param int    $min   Minimum.
	 * @param int    $max   Maximum.
	 * @param string $help  Help text.
	 * @return void
	 */
	private function number_field( string $key, string $label, int $value, int $min, int $max, string $help = '' ): void {
		printf(
			'<tr><th scope="row"><label for="bat-%1$s">%2$s</label></th><td><input type="number" class="small-text" id="bat-%1$s" name="settings[%1$s]" value="%3$d" min="%4$d" max="%5$d" aria-describedby="bat-%1$s-help"><p class="description" id="bat-%1$s-help">%6$s</p></td></tr>',
			esc_attr( $key ),
			esc_html( $label ),
			(int) $value,
			(int) $min,
			(int) $max,
			esc_html( $help )
		);
	}

	/**
	 * Prints a multiline row.
	 *
	 * @param string $key    Setting.
	 * @param string $label  Label.
	 * @param string $help   Help text.
	 * @param int    $length Longest text, or 0.
	 * @return void
	 */
	private function textarea( string $key, string $label, string $help, int $length = 0 ): void {
		$value = $this->settings->all()[ $key ];
		printf(
			'<tr><th scope="row"><label for="bat-%1$s">%2$s</label></th><td><textarea class="large-text" rows="4" id="bat-%1$s" name="settings[%1$s]" aria-describedby="bat-%1$s-help"%3$s>%4$s</textarea><p class="description" id="bat-%1$s-help">%5$s</p></td></tr>',
			esc_attr( $key ),
			esc_html( $label ),
			$length > 0 ? ' maxlength="' . (int) $length . '"' : '',
			esc_textarea( is_array( $value ) ? implode( "\n", $value ) : $value ),
			esc_html( $help )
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
			'max_images_run'      => __( 'Images per library run', 'brain-alt-text' ),
			'max_attempts'        => __( 'Attempts per image', 'brain-alt-text' ),
			'max_input_bytes'     => __( 'Largest image copy (KB)', 'brain-alt-text' ),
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
