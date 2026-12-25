<?php
/**
 * Log tab.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

/**
 * Shows, filters and empties the request log. For administrators only, like the whole page.
 *
 * @since 1.0.0
 */
class Log_Screen {

	const CLEAR     = 'brain_alt_text_clear_log';
	const PER_PAGE  = array( 20, 50, 100 );
	const PRESETS   = array( 1, 7, 30 );
	const PARAMETER = array( 'from', 'to', 'result', 'source', 'rows' );

	/**
	 * Checked values of the filter form.
	 *
	 * @var array{from: string, to: string, result: string, source: string, rows: int}
	 */
	private array $form;

	/**
	 * Filter for the log.
	 *
	 * @var array{from: string, to: string, status: string, source: string}
	 */
	private array $filter = Request_Log::ALL;

	/**
	 * Sums for the filter.
	 *
	 * @var array<string, int>
	 */
	private array $totals;

	/**
	 * Table.
	 *
	 * @var Log_List_Table
	 */
	private Log_List_Table $table;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param Settings         $settings Settings.
	 * @param Provider_Catalog $catalog  Providers.
	 * @param Request_Log      $log      Log.
	 */
	public function __construct( private Settings $settings, private Provider_Catalog $catalog, private Request_Log $log ) {}

	/**
	 * Registers the form handler.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function boot(): void {
		add_action( 'admin_post_' . self::CLEAR, array( $this, 'clear' ) );
	}

	/**
	 * Empties the log.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function clear(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to empty the log.', 'brain-alt-text' ), 403 );
		}
		check_admin_referer( self::CLEAR );

		$done = Installer::maybe_install() && $this->log->clear();
		add_settings_error( 'brain_alt_text', 'brain_alt_text_log', $done ? esc_html__( 'The log is empty.', 'brain-alt-text' ) : esc_html__( 'The log could not be emptied.', 'brain-alt-text' ), $done ? 'success' : 'error' );
		set_transient( 'settings_errors', get_settings_errors(), 30 );
		wp_safe_redirect( Admin_Page::url( 'log', array( 'settings-updated' => 'true' ) ) );
		exit;
	}

	/**
	 * Reads the filter and creates the table before output starts, because it registers its columns with the screen.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function prepare(): void {
		// Entries that are too old never show up, also when WP-Cron did not clean up.
		$this->log->purge( $this->settings->all()['log_days'] );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Selects what is shown and changes nothing.
		$input = array();
		foreach ( self::PARAMETER as $key ) {
			$input[ $key ] = isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$from = self::day( $input['from'] );
		$to   = self::day( $input['to'] );
		if ( $from && $to && $from > $to ) {
			list( $from, $to ) = array( $to, $from );
		}
		$this->form = array(
			'from'   => $from ? $from->format( 'Y-m-d' ) : '',
			'to'     => $to ? $to->format( 'Y-m-d' ) : '',
			'result' => isset( Labels::requests()[ $input['result'] ] ) ? $input['result'] : '',
			'source' => isset( Labels::sources()[ $input['source'] ] ) ? $input['source'] : '',
			'rows'   => in_array( (int) $input['rows'], self::PER_PAGE, true ) ? (int) $input['rows'] : self::PER_PAGE[0],
		);

		// Days are meant in the time zone of the site. The log uses UTC.
		$utc          = new \DateTimeZone( 'UTC' );
		$this->filter = array(
			'from'   => $from ? $from->setTimezone( $utc )->format( 'Y-m-d H:i:s' ) : Request_Log::ALL['from'],
			'to'     => $to ? $to->modify( '+1 day' )->setTimezone( $utc )->format( 'Y-m-d H:i:s' ) : Request_Log::ALL['to'],
			'status' => $this->form['result'],
			'source' => $this->form['source'],
		);
		$this->totals = $this->log->totals( $this->filter );
		$this->table  = new Log_List_Table( $this->log, $this->filter, $this->totals['requests'], $this->form['rows'], $this->catalog->providers() );
		$this->table->prepare_items();
	}

	/**
	 * Prints the tab.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function render(): void {
		$days = $this->settings->all()['log_days'];
		?>
		<div class="bat-intro bat-log-head">
			<div>
				<h2><?php esc_html_e( 'Request log', 'brain-alt-text' ); ?></h2>
				<p>
					<?php
					esc_html_e( 'Every request sent to your AI provider, with its result and use.', 'brain-alt-text' );
					echo ' ';
					echo esc_html(
						$days > 0
							/* translators: %s: Number of days. */
							? sprintf( _n( 'Entries are deleted after %s day.', 'Entries are deleted after %s days.', $days, 'brain-alt-text' ), number_format_i18n( $days ) )
							: __( 'Entries are kept until you empty the log.', 'brain-alt-text' )
					);
					?>
					<a href="<?php echo esc_url( Admin_Page::url( 'settings' ) ); ?>#bat-log"><?php esc_html_e( 'Change', 'brain-alt-text' ); ?></a>
				</p>
			</div>
			<?php if ( $this->totals['requests'] > 0 || Request_Log::ALL !== $this->filter ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="bat-clear-log">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::CLEAR ); ?>">
					<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( self::CLEAR ) ); ?>">
					<button type="submit" class="button" data-confirm="<?php esc_attr_e( 'Delete all log entries, not only the ones shown? This cannot be undone. Alt texts and the daily limit do not change.', 'brain-alt-text' ); ?>"><?php esc_html_e( 'Empty log', 'brain-alt-text' ); ?></button>
				</form>
			<?php endif; ?>
		</div>
		<?php
		$this->render_filter();
		$this->render_totals();
		echo '<div id="brain-alt-text-log">';
		$this->table->display();
		echo '</div>';
	}

	/**
	 * Prints the filter.
	 *
	 * @return void
	 */
	private function render_filter(): void {
		$today = current_datetime();
		$keep  = array_filter(
			array(
				'result' => $this->form['result'],
				'source' => $this->form['source'],
				'rows'   => self::PER_PAGE[0] === $this->form['rows'] ? '' : $this->form['rows'],
			)
		);
		$links = array( __( 'All', 'brain-alt-text' ) => array() );
		foreach ( self::PRESETS as $days ) {
			/* translators: %d: Number of days. */
			$label           = 1 === $days ? __( 'Today', 'brain-alt-text' ) : sprintf( __( 'Last %d days', 'brain-alt-text' ), $days );
			$links[ $label ] = array(
				'from' => $today->modify( '-' . ( $days - 1 ) . ' days' )->format( 'Y-m-d' ),
				'to'   => $today->format( 'Y-m-d' ),
			);
		}
		$current = array_filter(
			array(
				'from' => $this->form['from'],
				'to'   => $this->form['to'],
			)
		);
		?>
		<section class="bat-card bat-filter" aria-label="<?php esc_attr_e( 'Filter', 'brain-alt-text' ); ?>">
			<ul class="bat-presets">
				<?php foreach ( $links as $label => $dates ) : ?>
					<li><a href="<?php echo esc_url( Admin_Page::url( 'log', $dates + $keep ) ); ?>"<?php echo $dates === $current ? ' aria-current="true"' : ''; ?>><?php echo esc_html( $label ); ?></a></li>
				<?php endforeach; ?>
			</ul>
			<form method="get" action="<?php echo esc_url( admin_url( 'upload.php' ) ); ?>">
				<input type="hidden" name="page" value="<?php echo esc_attr( Admin_Page::SLUG ); ?>">
				<input type="hidden" name="tab" value="log">
				<p><label for="bat-log-from"><?php esc_html_e( 'From', 'brain-alt-text' ); ?></label><input type="date" id="bat-log-from" name="from" value="<?php echo esc_attr( $this->form['from'] ); ?>"></p>
				<p><label for="bat-log-to"><?php esc_html_e( 'To', 'brain-alt-text' ); ?></label><input type="date" id="bat-log-to" name="to" value="<?php echo esc_attr( $this->form['to'] ); ?>"></p>
				<?php
				$this->select( 'result', __( 'Status', 'brain-alt-text' ), array( '' => __( 'All', 'brain-alt-text' ) ) + Labels::requests() );
				$this->select( 'source', __( 'Started by', 'brain-alt-text' ), array( '' => __( 'All', 'brain-alt-text' ) ) + Labels::sources() );
				$this->select( 'rows', __( 'Rows per page', 'brain-alt-text' ), array_combine( self::PER_PAGE, array_map( 'number_format_i18n', self::PER_PAGE ) ) );
				?>
				<p class="bat-filter-actions">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Filter', 'brain-alt-text' ); ?></button>
					<?php if ( Request_Log::ALL !== $this->filter ) : ?>
						<a href="<?php echo esc_url( Admin_Page::url( 'log' ) ); ?>"><?php esc_html_e( 'Reset', 'brain-alt-text' ); ?></a>
					<?php endif; ?>
				</p>
			</form>
		</section>
		<?php
	}

	/**
	 * Prints the sums for the filter.
	 *
	 * @return void
	 */
	private function render_totals(): void {
		$sum = $this->totals;
		/* translators: 1: Tokens of the requests, 2: Tokens of the answers. */
		$tokens = 0 === $sum['counted'] ? __( 'tokens used', 'brain-alt-text' ) : sprintf( __( 'tokens used: %1$s in, %2$s out', 'brain-alt-text' ), number_format_i18n( $sum['input'] ), number_format_i18n( $sum['output'] ) );
		if ( $sum['priced'] > 0 && $sum['priced'] < $sum['requests'] ) {
			/* translators: 1: Number of requests with a known cost, 2: Number of all requests. */
			$cost = sprintf( __( 'estimated cost, known for %1$s of %2$s requests', 'brain-alt-text' ), number_format_i18n( $sum['priced'] ), number_format_i18n( $sum['requests'] ) );
		} else {
			$cost = __( 'estimated cost', 'brain-alt-text' );
		}
		?>
		<section class="bat-tiles" aria-label="<?php esc_attr_e( 'Sums for this filter', 'brain-alt-text' ); ?>">
			<div class="bat-tile"><strong><?php echo esc_html( number_format_i18n( $sum['requests'] ) ); ?></strong> <span><?php esc_html_e( 'requests', 'brain-alt-text' ); ?></span></div>
			<div class="bat-tile"><strong><?php echo esc_html( number_format_i18n( $sum['failed'] ) ); ?></strong> <span><?php esc_html_e( 'failed', 'brain-alt-text' ); ?></span></div>
			<div class="bat-tile"><strong><?php echo esc_html( 0 === $sum['counted'] ? '–' : number_format_i18n( $sum['input'] + $sum['output'] ) ); ?></strong> <span><?php echo esc_html( $tokens ); ?></span></div>
			<div class="bat-tile"><strong><?php echo esc_html( 0 === $sum['priced'] ? '–' : self::money( $sum['cost'] ) ); ?></strong> <span><?php echo esc_html( $cost ); ?></span>
				<?php if ( ! $this->has_prices() ) : ?>
					<a class="bat-tile-link" href="<?php echo esc_url( Admin_Page::url( 'settings' ) ); ?>#bat-log"><?php esc_html_e( 'Enter prices', 'brain-alt-text' ); ?></a>
				<?php endif; ?>
			</div>
		</section>
		<?php
	}

	/**
	 * An amount for people. Single requests cost fractions of a cent.
	 *
	 * @since 1.0.0
	 *
	 * @param int $cost Millionths of a dollar.
	 * @return string
	 */
	public static function money( int $cost ): string {
		if ( $cost > 0 && $cost < 100 ) {
			return '< $' . number_format_i18n( 0.0001, 4 );
		}

		return '$' . number_format_i18n( $cost / 1000000, $cost < 1000000 ? 4 : 2 );
	}

	/**
	 * Whether the cost of new requests can be estimated.
	 *
	 * @return bool
	 */
	private function has_prices(): bool {
		return null !== Request_Log::cost( $this->settings->all(), 0, 0 );
	}

	/**
	 * Prints a dropdown of the filter.
	 *
	 * @param string                    $key     Field.
	 * @param string                    $label   Label.
	 * @param array<int|string, string> $options Options.
	 * @return void
	 */
	private function select( string $key, string $label, array $options ): void {
		printf( '<p><label for="bat-log-%1$s">%2$s</label><select id="bat-log-%1$s" name="%1$s">', esc_attr( $key ), esc_html( $label ) );
		foreach ( $options as $value => $name ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( (string) $value ), selected( (string) $this->form[ $key ], (string) $value, false ), esc_html( $name ) );
		}
		echo '</select></p>';
	}

	/**
	 * Start of a day in the time zone of the site.
	 *
	 * @param string $date Date such as 2026-12-31.
	 * @return \DateTimeImmutable|null Null when the date is not valid.
	 */
	private static function day( string $date ): ?\DateTimeImmutable {
		$day = preg_match( '/^[12]\d{3}-\d\d-\d\d$/D', $date ) ? \DateTimeImmutable::createFromFormat( '!Y-m-d', $date, wp_timezone() ) : false;

		return $day && $day->format( 'Y-m-d' ) === $date ? $day : null;
	}
}
