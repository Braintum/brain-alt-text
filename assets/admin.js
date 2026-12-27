/**
 * Dashboard, review list, settings and support of Brain Alt Text.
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

	function dashboard( root ) {
		const part = ( name ) => root.querySelector( `[data-part="${ name }"]` );
		const fill = ( name, value ) => {
			part( name ).textContent = 'number' === typeof value ? number( value ) : value;
		};
		let status = window.brainAltTextStatus;
		let timer = 0;
		let working = 0;
		let queue = Promise.resolve();
		// Whether this person asked for the numbers here. A finished count from last week is not a question to answer now.
		let asked = false;
		// Whether this page does the work, because a person started it here and WP-Cron does not run.
		let driving = false;
		let sending = false;

		const say = ( text ) => {
			part( 'message' ).textContent = text;
			part( 'message' ).hidden = '' === text;
		};
		const pending = () => status.counts.waiting + status.counts.running;
		const counting = () => 'scanning' === status.run.phase;
		const adding = () => 'queueing' === status.run.phase;
		const askable = () => 'ready' === status.run.phase || 'limited' === status.run.phase;
		const batch = () => Math.min( status.run.left, status.maxRun );

		// How long the limits of this site make a number of images take.
		function duration( size ) {
			const days = Math.ceil( size / status.limit );
			if ( days > 1 ) {
				/* translators: 1: Daily limit, 2: Number of days. */
				return sprintf( __( 'With your limit of %1$s requests per day this takes about %2$s days.', 'brain-alt-text' ), number( status.limit ), number( days ) );
			}
			const minutes = Math.ceil( size / status.pace );
			return sprintf(
				/* translators: 1: Limit per minute, 2: Number of minutes. */
				_n( 'With your limit of %1$s requests per minute this takes about %2$s minute.', 'With your limit of %1$s requests per minute this takes about %2$s minutes.', minutes, 'brain-alt-text' ),
				number( status.pace ),
				number( minutes )
			);
		}

		function view() {
			if ( counting() || adding() || pending() > 0 ) {
				return 'working';
			}
			return asked && askable() ? 'confirm' : 'idle';
		}

		function renderProblem() {
			let text = '';
			if ( status.allowed && status.blocked ) {
				/* translators: %s: Reason. */
				text = sprintf( __( 'Generation stopped: %s Fix this, then choose Resume.', 'brain-alt-text' ), status.blocked );
			} else if ( status.limited && pending() > 0 ) {
				text = __( 'The daily limit is reached. Work continues by itself after midnight UTC.', 'brain-alt-text' );
			}
			fill( 'problem', text );
			part( 'problem' ).hidden = '' === text;
		}

		function renderIdle() {
			const { missing, unsupported, total } = status.coverage;
			const possible = missing - unsupported;
			let title = '';
			let text = '';
			if ( 0 === total ) {
				title = __( 'Your Media Library has no images yet', 'brain-alt-text' );
				text = __( 'Upload some and come back.', 'brain-alt-text' );
			} else if ( 0 === missing ) {
				title = __( 'All done', 'brain-alt-text' );
				text = __( 'Every image has alt text or is marked as not needing any.', 'brain-alt-text' );
			} else {
				/* translators: %s: Number of images. */
				title = sprintf( _n( '%s image has no alt text', '%s images have no alt text', missing, 'brain-alt-text' ), number( missing ) );
				text = ! status.allowed
					? __( 'Connect an AI provider to generate them, or write them yourself in the Media Library.', 'brain-alt-text' )
					: status.review
					? __( 'The AI writes a suggestion for each image. You review every one before it is used.', 'brain-alt-text' )
					: __( 'The AI writes a text for each image and saves it. Uncertain ones wait for your review.', 'brain-alt-text' );
				if ( status.allowed && unsupported > 0 ) {
					/* translators: %s: Number of images. */
					text += ' ' + sprintf( _n( '%s image has a format the AI cannot read, such as SVG or GIF.', '%s images have a format the AI cannot read, such as SVG or GIF.', unsupported, 'brain-alt-text' ), number( unsupported ) );
				}
			}
			if ( missing > 0 && status.counts.review > 0 ) {
				/* translators: %s: Number of suggestions. */
				text += ' ' + sprintf( _n( '%s suggestion already waits for your review.', '%s suggestions already wait for your review.', status.counts.review, 'brain-alt-text' ), number( status.counts.review ) );
			}
			if ( asked && 'canceled' === status.run.phase ) {
				text = __( 'The last run was stopped.', 'brain-alt-text' ) + ' ' + text;
			}
			fill( 'idle-title', title );
			fill( 'idle-text', text );
			part( 'scan' ).hidden = part( 'idle-hint' ).hidden = ! status.allowed || possible <= 0;
			part( 'browse' ).hidden = 0 === missing;
		}

		function renderConfirm() {
			const { counts, includeBlank, left } = status.run;
			const size = batch();
			const lines = [];
			if ( size > 0 ) {
				/* translators: %s: Provider name. */
				lines.push( sprintf( __( 'A reduced copy of each image is sent to %s. Each one is a request that may be billed.', 'brain-alt-text' ), status.provider ) );
				lines.push( duration( size ) );
				if ( left > size ) {
					/* translators: %s: Number of images. */
					lines.push( sprintf( __( '%s more can follow in the next run.', 'brain-alt-text' ), number( left - size ) ) );
				}
				lines.push( status.review ? __( 'Each text waits for your review.', 'brain-alt-text' ) : __( 'Texts are saved automatically. Uncertain ones wait for your review.', 'brain-alt-text' ) );
			}
			if ( counts.known ) {
				/* translators: %s: Number of images. */
				lines.push( sprintf( __( 'Left out, because they were already processed, dismissed or wait for review: %s.', 'brain-alt-text' ), number( counts.known ) ) );
			}
			fill(
				'confirm-title',
				size > 0
					? /* translators: %s: Number of images. */
					  sprintf( _n( 'Generate alt text for %s image?', 'Generate alt text for %s images?', size, 'brain-alt-text' ), number( size ) )
					: __( 'There is nothing new to generate', 'brain-alt-text' )
			);
			part( 'confirm-list' ).replaceChildren(
				...lines.map( ( text ) => {
					const line = document.createElement( 'li' );
					line.textContent = text;
					return line;
				} )
			);
			part( 'blank' ).hidden = ! counts.blank && ! includeBlank;
			part( 'include-blank' ).checked = includeBlank;
			fill(
				'blank-label',
				includeBlank
					? __( 'Include images whose alt text was saved empty. It may be empty on purpose.', 'brain-alt-text' )
					: /* translators: %s: Number of images. */
					  sprintf( __( 'Include %s images whose alt text was saved empty. It may be empty on purpose.', 'brain-alt-text' ), number( counts.blank ) )
			);
			part( 'start' ).hidden = ! status.allowed || size <= 0;
			fill( 'start', __( 'Start', 'brain-alt-text' ) );
		}

		function renderWorking() {
			const waiting = pending();
			const stopped = status.paused || '' !== status.blocked || ! status.allowed;
			const total = Math.max( status.run.queued, waiting );
			const done = total - waiting;
			const bar = root.querySelector( 'progress' );
			if ( counting() || adding() ) {
				fill( 'working-title', counting() ? __( 'Counting images…', 'brain-alt-text' ) : __( 'Preparing the images…', 'brain-alt-text' ) );
				fill( 'working-text', counting() ? __( 'Nothing is sent yet.', 'brain-alt-text' ) : '' );
				bar.value = status.run.percent;
			} else {
				fill( 'working-title', stopped ? __( 'Paused', 'brain-alt-text' ) : __( 'Generating alt text…', 'brain-alt-text' ) );
				/* translators: 1: Number of finished images, 2: Number of all images. */
				const progress = sprintf( __( '%1$s of %2$s done.', 'brain-alt-text' ), number( done ), number( total ) );
				fill( 'working-text', stopped ? progress : [ progress, duration( waiting ), driving || status.late ? '' : __( 'You can leave this page, the work goes on in the background.', 'brain-alt-text' ) ].join( ' ' ) );
				bar.value = total ? ( 100 * done ) / total : 0;
			}
			part( 'here' ).hidden = ! driving || stopped;
			part( 'late' ).hidden = part( 'continue' ).hidden = ! status.late || driving;
			const show = {
				pause: ! stopped && waiting > 0 && ! counting(),
				resume: status.allowed && stopped,
				cancel: true,
			};
			Object.keys( show ).forEach( ( action ) => {
				root.querySelector( `[data-queue="${ action }"]` ).hidden = ! show[ action ];
			} );
		}

		function render() {
			const { coverage, counts } = status;
			const current = view();
			fill( 'percent', coverage.percent + ' %' );
			part( 'bar' ).style.width = coverage.percent + '%';
			[ 'present', 'missing', 'marked' ].forEach( ( key ) => fill( key, coverage[ key ] ) );
			[ 'review', 'succeeded', 'failed' ].forEach( ( key ) => fill( key, counts[ key ] ) );
			root.querySelector( '[data-tile="review"]' ).classList.toggle( 'has-items', counts.review > 0 );
			root.querySelector( '[data-queue="retry-failed"]' ).hidden = ! status.allowed || 0 === counts.failed;
			/* translators: 1: Number of requests, 2: Daily limit. */
			fill( 'usage', sprintf( __( '%1$s of %2$s', 'brain-alt-text' ), number( status.usage ), number( status.limit ) ) );
			fill( 'uploads', status.uploads && status.allowed ? __( 'On: new images get alt text by themselves.', 'brain-alt-text' ) : __( 'Off: new images are not processed.', 'brain-alt-text' ) );
			renderProblem();
			renderIdle();
			renderConfirm();
			renderWorking();
			root.querySelectorAll( '[data-view]' ).forEach( ( element ) => {
				element.hidden = element.dataset.view !== current;
			} );
		}

		// Does the next part of the work. Not in the queue of requests, so Pause and Stop work meanwhile.
		async function drive() {
			if ( ! driving || sending || status.paused || status.blocked || counting() || adding() || ! pending() ) {
				return;
			}
			sending = true;
			try {
				await post( '/queue/work' );
			} catch ( error ) {
				driving = false;
				say( errorText( error ) );
			}
			sending = false;
		}

		// Polls only while something is moving and the page is visible.
		function plan() {
			clearTimeout( timer );
			if ( ! status.busy || document.hidden || working ) {
				return;
			}
			const active = counting() || adding();
			drive();
			timer = setTimeout(
				() => load( active ? () => post( '/library/continue' ) : () => wp.apiFetch( { path: 'brain-alt-text/v1/status' } ), true ),
				active ? 500 : driving ? 3000 : POLL_INTERVAL
			);
		}

		// Requests run one after another, so a click during an update is not lost.
		function load( request, silent ) {
			working++;
			clearTimeout( timer );
			queue = queue.then( () => update( request, silent ) );
		}

		async function update( request, silent ) {
			const before = view();
			try {
				status = await request();
				if ( ! silent ) {
					say( '' );
				}
				render();
				const after = view();
				if ( before !== after ) {
					if ( 'confirm' === after ) {
						part( 'confirm-title' ).focus();
					} else {
						wp.a11y.speak( part( after + '-title' ).textContent );
					}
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
					driving = ! status.cron && [ 'resume', 'retry-failed' ].includes( button.dataset.queue );
					load( () => post( '/queue/' + button.dataset.queue ) );
				}
			} );
		} );
		const scan = ( blank ) => {
			asked = true;
			load( () => post( '/library/scan', { include_blank: blank } ) );
		};
		part( 'scan' ).addEventListener( 'click', () => scan( false ) );
		part( 'include-blank' ).addEventListener( 'change', ( event ) => scan( event.target.checked ) );
		part( 'start' ).addEventListener( 'click', () => {
			asked = false;
			driving = ! status.cron;
			load( () => post( '/library/start', { run: status.run.id } ) );
		} );
		part( 'continue' ).addEventListener( 'click', () => {
			driving = true;
			render();
			plan();
		} );
		part( 'not-now' ).addEventListener( 'click', () => {
			asked = false;
			render();
			part( 'scan' ).focus();
		} );
		document.addEventListener( 'visibilitychange', plan );

		root.hidden = false;
		render();
		plan();
	}

	function review( root ) {
		pickRows( root );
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
				if ( 'generate' === action && field ) {
					field.value = result.alt;
					message.textContent = [ __( 'New suggestion.', 'brain-alt-text' ), ...result.notes ].join( ' ' );
					buttons.forEach( ( item ) => ( item.disabled = false ) );
					button.focus();
					return;
				}
				message.textContent = 'generate' === action ? __( 'The suggestion is ready under "Needs review".', 'brain-alt-text' ) : result.message;
				buttons.forEach( ( item ) => item.remove() );
				row.querySelectorAll( '.bat-pick' ).forEach( ( item ) => item.remove() );
				root.dispatchEvent( new Event( 'change' ) );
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

	// Saves several checked suggestions, one after another, so each one passes the same checks.
	function pickRows( root ) {
		const save = document.getElementById( 'bat-save-picked' );
		if ( ! save ) {
			return;
		}
		const message = document.getElementById( 'bat-picked' );
		const picked = () => [ ...root.querySelectorAll( '.bat-pick:checked' ) ];

		const refresh = () => {
			const count = picked().length;
			save.disabled = 0 === count;
			/* translators: %s: Number of images. */
			message.textContent = count ? sprintf( _n( '%s selected', '%s selected', count, 'brain-alt-text' ), number( count ) ) : '';
		};
		root.addEventListener( 'change', refresh );
		// WordPress handles the boxes in the table head on click, without telling the other boxes.
		root.addEventListener( 'click', ( event ) => {
			if ( event.target.closest( '.check-column' ) ) {
				setTimeout( refresh );
			}
		} );
		save.addEventListener( 'click', async () => {
			let saved = 0;
			let failed = 0;
			save.disabled = true;
			for ( const box of picked() ) {
				const row = box.closest( 'tr' );
				const field = row.querySelector( 'textarea' );
				const actions = row.querySelector( '[data-attachment]' );
				const status = actions.querySelector( '[role="status"]' );
				try {
					const result = await post( `/attachments/${ actions.dataset.attachment }/approve`, { alt: field.value, expected: field.dataset.expected } );
					status.textContent = result.message;
					actions.querySelectorAll( 'button' ).forEach( ( item ) => item.remove() );
					field.readOnly = true;
					box.remove();
					saved++;
				} catch ( error ) {
					status.textContent = errorText( error );
					box.checked = false;
					failed++;
				}
			}
			root.querySelectorAll( '.check-column input' ).forEach( ( item ) => ( item.checked = false ) );
			/* translators: %s: Number of images. */
			message.textContent = sprintf( __( 'Saved: %s.', 'brain-alt-text' ), number( saved ) );
			if ( failed ) {
				/* translators: %s: Number of images. */
				message.textContent += ' ' + sprintf( __( 'Not saved: %s. The reason is next to each image.', 'brain-alt-text' ), number( failed ) );
			}
		} );
	}

	function settings( form ) {
		const unsaved = form.querySelector( '[data-part="unsaved"]' );
		let changed = false;
		form.addEventListener( 'change', () => {
			changed = true;
			unsaved.textContent = __( 'You have unsaved changes.', 'brain-alt-text' );
		} );
		form.addEventListener( 'submit', () => ( changed = false ) );
		window.addEventListener( 'beforeunload', ( event ) => {
			if ( changed ) {
				event.preventDefault();
			}
		} );

		const revoke = form.querySelector( '[form="bat-revoke"]' );
		if ( revoke ) {
			revoke.addEventListener( 'click', ( event ) => {
				if ( ! confirmed( revoke ) ) {
					event.preventDefault();
				} else {
					changed = false;
				}
			} );
		}
		const button = document.getElementById( 'bat-load-models' );
		if ( button ) {
			models( button );
		}
	}

	function clearLog( form ) {
		form.addEventListener( 'submit', ( event ) => {
			if ( ! confirmed( form.querySelector( 'button' ) ) ) {
				event.preventDefault();
			}
		} );
	}

	function support( root ) {
		const field = root.querySelector( 'textarea' );
		const message = root.querySelector( '[role="status"]' );
		root.querySelector( 'button' ).addEventListener( 'click', async () => {
			let copied = false;
			try {
				await navigator.clipboard.writeText( field.value );
				copied = true;
			} catch ( error ) {
				// Browsers offer the clipboard on HTTPS only. The older way needs a selection.
				field.select();
				copied = document.execCommand( 'copy' );
			}
			message.textContent = copied
				? __( 'Copied. Paste it into your message.', 'brain-alt-text' )
				: __( 'Select the text and copy it yourself.', 'brain-alt-text' );
		} );
	}

	function approval( form ) {
		const provider = document.getElementById( 'bat-provider' );
		provider.addEventListener( 'change', () => {
			form.querySelector( '[data-part="provider-name"]' ).textContent = provider.selectedOptions[ 0 ].textContent;
			// The approval names the provider, so it has to be given again.
			form.querySelector( '[name="agree"]' ).checked = false;
		} );
	}

	function models( button ) {
		const message = document.getElementById( 'bat-models-message' );
		const field = document.getElementById( 'bat-model_id' );
		button.addEventListener( 'click', async () => {
			button.disabled = true;
			message.textContent = __( 'Loading…', 'brain-alt-text' );
			try {
				const list = await post( '/models' );
				const current = field.value;
				const groups = new Map( [ [ '', field ] ] );
				field.replaceChildren();
				list.forEach( ( { id, name, group } ) => {
					if ( ! groups.has( group ) ) {
						const element = document.createElement( 'optgroup' );
						element.label = group;
						field.append( element );
						groups.set( group, element );
					}
					groups.get( group ).append( new Option( name, id ) );
				} );
				field.value = current;
				message.textContent = __( 'The list is up to date.', 'brain-alt-text' );
			} catch ( error ) {
				message.textContent = errorText( error );
			}
			button.disabled = false;
		} );
	}

	document.addEventListener( 'DOMContentLoaded', () => {
		const start = ( id, callback ) => {
			const element = document.getElementById( id );
			if ( element ) {
				callback( element );
			}
		};
		start( 'brain-alt-text-overview', dashboard );
		start( 'brain-alt-text-images', review );
		start( 'bat-settings', settings );
		start( 'bat-clear-log', clearLog );
		start( 'bat-approve', approval );
		start( 'bat-support-details', support );
	} );
} )( window.wp );
