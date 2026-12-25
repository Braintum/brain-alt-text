/**
 * Overview, image list, model list and attachment box of Brain Alt Text.
 *
 * Plain JavaScript without a build step. All text goes into the page with
 * textContent, never as HTML.
 */
( function ( wp ) {
	'use strict';

	const { __, _n, sprintf } = wp.i18n;
	const POLL_INTERVAL = 10000;

	const post = ( path, data = {} ) =>
		wp.apiFetch( { path: 'brain-alt-text/v1' + path, method: 'POST', data } );
	const errorText = ( error ) =>
		( error && error.message ) || __( 'The request failed. Try again.', 'brain-alt-text' );
	const number = ( value ) => value.toLocaleString( document.documentElement.lang || undefined );
	const confirmed = ( button ) => ! button.dataset.confirm || window.confirm( button.dataset.confirm ); // eslint-disable-line no-alert

	function overview( root ) {
		const part = ( name ) => root.querySelector( `[data-part="${ name }"]` );
		let status = window.brainAltTextStatus;
		let timer = 0;
		let working = 0;
		let queue = Promise.resolve();

		const say = ( text ) => {
			part( 'message' ).textContent = text;
		};

		function stateText() {
			if ( ! status.allowed ) {
				return __( 'Processing is off.', 'brain-alt-text' );
			}
			const lines = [];
			if ( status.blocked ) {
				/* translators: %s: Reason. */
				lines.push( sprintf( __( 'Stopped because of a problem: %s Fix it, then choose Resume.', 'brain-alt-text' ), status.blocked ) );
			} else if ( status.paused ) {
				lines.push( __( 'Paused.', 'brain-alt-text' ) );
			} else if ( status.limited ) {
				lines.push( __( 'The daily limit is reached. Work continues after midnight UTC.', 'brain-alt-text' ) );
			}
			lines.push(
				/* translators: 1: Provider name, 2: Number of requests, 3: Daily limit. */
				sprintf( __( 'Provider: %1$s. Requests today: %2$s of %3$s.', 'brain-alt-text' ), status.provider, number( status.usage ), number( status.limit ) )
			);
			lines.push( status.uploads ? __( 'New uploads are processed automatically.', 'brain-alt-text' ) : __( 'New uploads are not processed.', 'brain-alt-text' ) );
			if ( status.last ) {
				/* translators: %s: Time, for example "5 minutes ago". */
				lines.push( sprintf( __( 'Last successful background request: %s.', 'brain-alt-text' ), status.last ) );
			}
			return lines.join( ' ' );
		}

		function renderCounts() {
			const labels = {
				waiting: __( 'Waiting', 'brain-alt-text' ),
				running: __( 'In progress', 'brain-alt-text' ),
				review: __( 'Needs review', 'brain-alt-text' ),
				succeeded: __( 'Saved', 'brain-alt-text' ),
				failed: __( 'Failed', 'brain-alt-text' ),
				skipped: __( 'Skipped', 'brain-alt-text' ),
				canceled: __( 'Canceled', 'brain-alt-text' ),
			};
			part( 'counts' ).replaceChildren(
				...Object.keys( labels ).map( ( key ) => {
					const row = document.createElement( 'tr' );
					const head = document.createElement( 'th' );
					const cell = document.createElement( 'td' );
					head.scope = 'row';
					head.textContent = labels[ key ];
					cell.textContent = number( status.counts[ key ] );
					row.append( head, cell );
					return row;
				} )
			);
		}

		function resultLines() {
			const { phase, counts, queued, left, includeBlank } = status.run;
			if ( 'none' === phase || 'scanning' === phase ) {
				return [];
			}
			const lines = [];
			if ( 'canceled' === phase ) {
				lines.push( __( 'The last library run was canceled.', 'brain-alt-text' ) );
				return lines;
			}
			lines.push(
				/* translators: 1: Number of images without alt text, 2: Number of all images. */
				sprintf( __( '%1$s of %2$s images can get alt text.', 'brain-alt-text' ), number( counts.candidates ), number( counts.images ) )
			);
			if ( counts.blank && ! includeBlank ) {
				/* translators: %s: Number of images. */
				lines.push( sprintf( __( 'Not included, because their alt text is empty: %s.', 'brain-alt-text' ), number( counts.blank ) ) );
			}
			if ( counts.known ) {
				/* translators: %s: Number of images. */
				lines.push( sprintf( __( 'Not included, because they are already in the image list: %s.', 'brain-alt-text' ), number( counts.known ) ) );
			}
			if ( counts.marked ) {
				/* translators: %s: Number of images. */
				lines.push( sprintf( __( 'Marked as decorative or excluded: %s.', 'brain-alt-text' ), number( counts.marked ) ) );
			}
			if ( counts.unsupported ) {
				/* translators: %s: Number of images. */
				lines.push( sprintf( __( 'Not a JPEG, PNG or WebP image: %s.', 'brain-alt-text' ), number( counts.unsupported ) ) );
			}
			if ( 'ready' !== phase ) {
				/* translators: %s: Number of images. */
				lines.push( sprintf( __( 'Added to the queue by this run: %s.', 'brain-alt-text' ), number( queued ) ) );
			}
			if ( ( 'ready' === phase || 'limited' === phase ) && left > 0 ) {
				const batch = Math.min( left, status.maxRun );
				const days = Math.ceil( batch / status.limit );
				lines.push(
					sprintf(
						/* translators: 1: Number of requests, 2: Number of days. */
						_n(
							'Starting sends about %1$s requests, more if some must be repeated. At your daily limit this takes about %2$s day.',
							'Starting sends about %1$s requests, more if some must be repeated. At your daily limit this takes about %2$s days.',
							days,
							'brain-alt-text'
						),
						number( batch ),
						number( days )
					)
				);
				lines.push(
					status.review
						? __( 'You review every suggestion before it is saved.', 'brain-alt-text' )
						: __( 'Checked text is saved automatically. Your provider may bill each request.', 'brain-alt-text' )
				);
			}
			return lines;
		}

		function render() {
			const { run, counts } = status;
			const active = 'scanning' === run.phase || 'queueing' === run.phase;
			const stopped = status.paused || '' !== status.blocked;
			const pending = counts.waiting + counts.running;
			const batch = Math.min( run.left, status.maxRun );

			part( 'state' ).textContent = stateText();
			part( 'late' ).hidden = ! status.late;
			renderCounts();

			const show = {
				pause: status.allowed && ! stopped && pending > 0,
				resume: status.allowed && stopped,
				cancel: pending > 0 || active,
				'retry-failed': status.allowed && counts.failed > 0,
			};
			Object.keys( show ).forEach( ( action ) => {
				root.querySelector( `[data-queue="${ action }"]` ).hidden = ! show[ action ];
			} );

			part( 'progress' ).hidden = ! active;
			part( 'progress-label' ).textContent =
				'queueing' === run.phase ? __( 'Adding images to the queue…', 'brain-alt-text' ) : __( 'Counting images…', 'brain-alt-text' );
			root.querySelector( 'progress' ).value = run.percent;
			part( 'result' ).replaceChildren(
				...resultLines().map( ( text ) => {
					const line = document.createElement( 'p' );
					line.textContent = text;
					return line;
				} )
			);

			const start = part( 'start' );
			start.hidden = ! ( status.allowed && ( 'ready' === run.phase || 'limited' === run.phase ) && batch > 0 );
			/* translators: %s: Number of images. */
			start.textContent = sprintf( _n( 'Generate alt text for %s image', 'Generate alt text for %s images', batch, 'brain-alt-text' ), number( batch ) );
			part( 'scan' ).hidden = active;
		}

		// Polls only while something is moving and the page is visible.
		function plan() {
			clearTimeout( timer );
			if ( ! status.busy || document.hidden || working ) {
				return;
			}
			const active = 'scanning' === status.run.phase || 'queueing' === status.run.phase;
			timer = setTimeout(
				() => load( active ? () => post( '/library/continue' ) : () => wp.apiFetch( { path: 'brain-alt-text/v1/status' } ), true ),
				active ? 500 : POLL_INTERVAL
			);
		}

		// Requests run one after another, so a click during an update is not lost.
		function load( request, silent ) {
			working++;
			clearTimeout( timer );
			queue = queue.then( () => update( request, silent ) );
		}

		async function update( request, silent ) {
			const before = status.run.phase;
			try {
				status = await request();
				if ( ! silent ) {
					say( '' );
				}
				render();
				if ( before !== status.run.phase && [ 'ready', 'limited', 'done' ].includes( status.run.phase ) ) {
					wp.a11y.speak( resultLines().join( ' ' ) );
				}
			} catch ( error ) {
				say( errorText( error ) );
				// Do not repeat a failing request in a tight loop.
				status.busy = false;
			}
			working--;
			plan();
		}

		root.querySelectorAll( '[data-queue]' ).forEach( ( button ) => {
			button.addEventListener( 'click', () => {
				if ( confirmed( button ) ) {
					load( () => post( '/queue/' + button.dataset.queue ) );
				}
			} );
		} );
		part( 'scan' )
			.querySelector( 'button' )
			.addEventListener( 'click', () =>
				load( () => post( '/library/scan', { include_blank: document.getElementById( 'brain-alt-text-blank' ).checked } ) )
			);
		part( 'start' ).addEventListener( 'click', () => load( () => post( '/library/start', { run: status.run.id } ) ) );
		document.addEventListener( 'visibilitychange', plan );

		const tryButton = part( 'try' );
		if ( tryButton ) {
			const frame = wp.media( {
				title: __( 'Choose an image to send', 'brain-alt-text' ),
				button: { text: __( 'Send and generate', 'brain-alt-text' ) },
				library: { type: [ 'image/jpeg', 'image/png', 'image/webp' ] },
				multiple: false,
			} );
			// WordPress would open the upload tab first.
			frame.on( 'open', () => frame.content.mode( 'browse' ) );
			frame.on( 'select', async () => {
				const id = frame.state().get( 'selection' ).first().id;
				const box = part( 'try-result' );
				tryButton.disabled = true;
				part( 'try-link' ).hidden = true;
				box.textContent = __( 'Generating…', 'brain-alt-text' );
				wp.a11y.speak( box.textContent );
				try {
					const result = await post( `/attachments/${ id }/generate` );
					const text = document.createElement( 'blockquote' );
					const notes = document.createElement( 'p' );
					text.textContent = result.alt || __( '(no text)', 'brain-alt-text' );
					notes.textContent = [ ...result.notes, `${ result.provider }, ${ result.model }` ].join( ' ' );
					box.replaceChildren( text, notes );
					part( 'try-link' ).hidden = false;
				} catch ( error ) {
					box.textContent = errorText( error );
				}
				wp.a11y.speak( box.textContent );
				tryButton.disabled = false;
				load( () => wp.apiFetch( { path: 'brain-alt-text/v1/status' } ), true );
			} );
			tryButton.addEventListener( 'click', () => frame.open() );
		}

		root.hidden = false;
		render();
		plan();
	}

	function images( root ) {
		root.addEventListener( 'click', async ( event ) => {
			const button = event.target.closest( '[data-action]' );
			if ( ! button || ! confirmed( button ) ) {
				return;
			}

			const box = button.closest( '[data-attachment]' );
			const row = button.closest( 'tr' );
			const field = row.querySelector( 'textarea' );
			const message = box.querySelector( '[role="status"]' );
			const buttons = box.querySelectorAll( 'button' );
			const path = `/attachments/${ box.dataset.attachment }/`;
			const action = button.dataset.action;
			const requests = {
				approve: () => post( path + 'approve', { alt: field.value, expected: field.dataset.expected } ),
				decorative: () => post( path + 'mark', { mark: 'decorative', marked: true } ),
				excluded: () => post( path + 'mark', { mark: 'excluded', marked: true } ),
				undecorative: () => post( path + 'mark', { mark: 'decorative', marked: false } ),
				unexcluded: () => post( path + 'mark', { mark: 'excluded', marked: false } ),
			};

			buttons.forEach( ( item ) => ( item.disabled = true ) );
			message.textContent = 'generate' === action ? __( 'Generating…', 'brain-alt-text' ) : __( 'Saving…', 'brain-alt-text' );
			try {
				const result = await ( requests[ action ] || ( () => post( path + action ) ) )();
				if ( 'generate' === action ) {
					field.value = result.alt;
					message.textContent = [ __( 'New suggestion.', 'brain-alt-text' ), ...result.notes ].join( ' ' );
					buttons.forEach( ( item ) => ( item.disabled = false ) );
					button.focus();
					return;
				}
				message.textContent = result.message;
				buttons.forEach( ( item ) => item.remove() );
				if ( field ) {
					field.readOnly = true;
				}
				// The button that had the focus is gone.
				message.focus();
			} catch ( error ) {
				message.textContent = errorText( error );
				buttons.forEach( ( item ) => ( item.disabled = false ) );
				button.focus();
			}
		} );
	}

	function models( button ) {
		const message = document.getElementById( 'bat-models-message' );
		button.addEventListener( 'click', async () => {
			button.disabled = true;
			message.textContent = __( 'Loading…', 'brain-alt-text' );
			try {
				const list = await post( '/models' );
				document.getElementById( 'bat-models' ).replaceChildren(
					...list.map( ( model ) => {
						const option = document.createElement( 'option' );
						option.value = model.id;
						option.label = model.name;
						return option;
					} )
				);
				message.textContent = sprintf(
					/* translators: %s: Number of models. */
					_n( '%s model can read images. Choose it in the field.', '%s models can read images. Choose one in the field.', list.length, 'brain-alt-text' ),
					number( list.length )
				);
			} catch ( error ) {
				message.textContent = errorText( error );
			}
			button.disabled = false;
		} );
	}

	function attachment( box ) {
		const part = ( name ) => box.querySelector( `[data-part="${ name }"]` );
		const field = document.getElementById( 'brain-alt-text-suggestion' );
		const target = document.getElementById( 'attachment_alt' );
		const generate = part( 'generate' );

		if ( generate ) {
			generate.addEventListener( 'click', async () => {
				generate.disabled = true;
				part( 'message' ).textContent = __( 'Generating…', 'brain-alt-text' );
				try {
					const result = await post( `/attachments/${ box.dataset.attachment }/generate` );
					field.value = result.alt;
					part( 'suggestion' ).hidden = false;
					part( 'message' ).textContent = [ __( 'Check the suggestion before you use it.', 'brain-alt-text' ), ...result.notes ].join( ' ' );
				} catch ( error ) {
					part( 'message' ).textContent = errorText( error );
				}
				generate.disabled = false;
			} );
		}

		part( 'use' ).addEventListener( 'click', () => {
			if ( ! target ) {
				return;
			}
			// eslint-disable-next-line no-alert
			if ( target.value.trim() && target.value !== field.value && ! window.confirm( __( 'Replace the text in the alt text field?', 'brain-alt-text' ) ) ) {
				return;
			}
			target.value = field.value;
			target.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			target.focus();
			part( 'message' ).textContent = __( 'Copied. Choose Update to save it.', 'brain-alt-text' );
		} );
	}

	document.addEventListener( 'DOMContentLoaded', () => {
		const start = ( id, callback ) => {
			const element = document.getElementById( id );
			if ( element ) {
				callback( element );
			}
		};
		start( 'brain-alt-text-overview', overview );
		start( 'brain-alt-text-images', images );
		start( 'bat-load-models', models );
		start( 'brain-alt-text-box', attachment );
	} );
} )( window.wp );
