/**
 * The alt text control of Brain Alt Text.
 *
 * One control for three places: a cell in the Media Library list, the details in the
 * media popup, and the attachment edit screen. Plain JavaScript without a build step.
 * All text goes into the page as text, never as HTML.
 */
( function ( wp ) {
	'use strict';

	const { __, sprintf } = wp.i18n;
	const POLL_INTERVAL = 8000;
	const lists = [];

	const post = ( path, data = {} ) =>
		wp.apiFetch( { path: 'brain-alt-text/v1/attachments' + path, method: 'POST', data } );
	const load = ( ids ) =>
		wp.apiFetch( { path: 'brain-alt-text/v1/attachments?' + ids.map( ( id ) => 'ids[]=' + id ).join( '&' ) } );
	const errorText = ( error ) =>
		( error && error.message ) || __( 'The request failed. Try again.', 'brain-alt-text' );

	function element( tag, props = {}, ...children ) {
		const node = document.createElement( tag );
		Object.entries( props ).forEach( ( [ key, value ] ) => {
			if ( key in node ) {
				node[ key ] = value;
			} else {
				node.setAttribute( key, value );
			}
		} );
		node.append( ...children.filter( Boolean ) );
		return node;
	}

	/**
	 * Draws the control and reacts to it.
	 *
	 * @param {HTMLElement}      root    Element to fill.
	 * @param {Object}           state   State from Image_State.
	 * @param {Object}           options Options.
	 * @param {string}           options.mode   Either list, popup or field.
	 * @param {HTMLElement|null} options.target Alt text field of WordPress, if there is one.
	 * @param {Function}         options.saved  Called with the new text after saving.
	 */
	function control( root, state, { mode, target = null, saved = () => {} } ) {
		let view = 'idle';
		let draft = null;
		let working = '';
		let message = '';
		let failed = false;
		let previous = null;

		const body = element( 'div' );
		const status = element( 'p', { className: 'bat-status', tabIndex: -1, role: 'status' } );
		root.replaceChildren( body, status );
		root.classList.add( 'is-' + mode );

		const button = ( label, action, className = 'button' ) =>
			// The title of the image tells the buttons of different rows apart.
			element( 'button', { type: 'button', className, textContent: label, disabled: '' !== working, onclick: action, 'aria-label': 'list' === mode ? `${ label }: ${ state.title }` : label } );

		function say( text, isError = false ) {
			message = text;
			failed = isError;
		}

		async function run( label, task ) {
			working = label;
			say( '' );
			render();
			let ok = true;
			try {
				await task();
			} catch ( error ) {
				ok = false;
				say( errorText( error ), true );
			}
			working = '';
			render();
			if ( 'edit' === view && ok ) {
				body.querySelector( 'textarea' ).focus();
			} else {
				// The button that had the focus may be gone.
				status.focus( { preventScroll: true } );
			}
		}

		const generate = () =>
			run( __( 'Generating…', 'brain-alt-text' ), async () => {
				const result = await post( `/${ state.id }/generate` );
				state.suggestion = result.alt;
				state.busy = state.waiting = false;
				state.note = '';
				if ( ! result.alt ) {
					view = 'idle';
					say( result.notes.join( ' ' ) );
				} else if ( 'field' === mode ) {
					use( result.notes );
				} else {
					draft = result.alt;
					view = 'edit';
					say( [ __( 'Check the text, then save it.', 'brain-alt-text' ), ...result.notes ].join( ' ' ) );
				}
			} );

		// On the edit screen the person saves with the Update button of WordPress.
		function use( notes = [] ) {
			previous = target.value;
			target.value = state.suggestion;
			target.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			say( [ __( 'Text added. Check it, then choose Update to save.', 'brain-alt-text' ), ...notes ].join( ' ' ) );
		}

		const save = () =>
			run( __( 'Saving…', 'brain-alt-text' ), async () => {
				const alt = body.querySelector( 'textarea' ) ? body.querySelector( 'textarea' ).value : draft;
				draft = alt;
				await post( `/${ state.id }/${ state.suggestion ? 'approve' : 'alt' }`, { alt, expected: state.alt } );
				state = ( await load( [ state.id ] ) )[ 0 ] || state;
				view = 'idle';
				say( __( 'Saved.', 'brain-alt-text' ) );
				saved( state.alt );
			} );

		const change = ( path, data, text ) =>
			run( __( 'Saving…', 'brain-alt-text' ), async () => {
				await post( `/${ state.id }/${ path }`, data );
				state = ( await load( [ state.id ] ) )[ 0 ] || state;
				view = 'idle';
				say( text );
			} );

		function open( text ) {
			draft = text;
			view = 'edit';
			say( '' );
			render();
			body.querySelector( 'textarea' ).focus();
		}

		function close() {
			view = 'idle';
			say( '' );
			render();
			status.focus( { preventScroll: true } );
		}

		function editor() {
			const id = 'bat-edit-' + state.id;
			const count = element( 'span', { className: 'bat-length' } );
			const field = element( 'textarea', { id, rows: 3, value: draft, disabled: '' !== working } );
			const measure = () => {
				/* translators: %d: Number of characters. */
				count.textContent = sprintf( __( '%d characters', 'brain-alt-text' ), field.value.length );
			};
			field.addEventListener( 'input', () => {
				draft = field.value;
				measure();
			} );
			measure();
			return [
				/* translators: %s: Image title. */
				element( 'label', { htmlFor: id, className: 'screen-reader-text', textContent: sprintf( __( 'Alt text for %s', 'brain-alt-text' ), state.title ) } ),
				field,
				count,
				element(
					'div',
					{ className: 'bat-buttons' },
					button( state.suggestion && state.alt ? __( 'Replace', 'brain-alt-text' ) : __( 'Save', 'brain-alt-text' ), save, 'button button-primary' ),
					state.can && button( state.suggestion ? __( 'Try again', 'brain-alt-text' ) : __( 'Generate', 'brain-alt-text' ), generate ),
					state.suggestion && button( __( 'Discard', 'brain-alt-text' ), () => change( 'dismiss', {}, __( 'Discarded.', 'brain-alt-text' ) ), 'button-link' ),
					button( __( 'Close', 'brain-alt-text' ), close, 'button-link' )
				),
			];
		}

		function badge( text, type ) {
			return element( 'span', { className: 'bat-badge is-' + type, textContent: text } );
		}

		function idle() {
			const parts = [];
			const buttons = [];
			const possible = state.can && ( ! state.busy || state.waiting );
			const label = state.waiting ? __( 'Generate now', 'brain-alt-text' ) : state.alt.trim() ? __( 'Generate new', 'brain-alt-text' ) : __( 'Generate', 'brain-alt-text' );

			if ( 'list' === mode ) {
				if ( state.alt.trim() ) {
					parts.push( element( 'p', { className: 'bat-text', textContent: state.alt } ) );
				} else if ( ! state.mark && ! state.busy && ! state.suggestion ) {
					parts.push( badge( __( 'Missing', 'brain-alt-text' ), 'missing' ) );
				}
			}
			if ( state.mark ) {
				parts.push( badge( 'decorative' === state.mark ? __( 'Decorative', 'brain-alt-text' ) : __( 'Never sent to AI', 'brain-alt-text' ), 'neutral' ) );
			} else if ( state.busy ) {
				parts.push( badge( __( 'Waiting to be generated', 'brain-alt-text' ), 'busy' ) );
			} else if ( state.suggestion && ( ! target || target.value !== state.suggestion ) ) {
				parts.push( badge( __( 'Suggestion ready', 'brain-alt-text' ), 'good' ) );
				if ( 'field' === mode ) {
					parts.push( element( 'p', { className: 'bat-text', textContent: state.suggestion } ) );
				}
			}

			if ( 'field' === mode ) {
				if ( state.suggestion && target.value !== state.suggestion ) {
					buttons.push( button( __( 'Use suggestion', 'brain-alt-text' ), () => {
						use();
						render();
						target.focus();
					} ) );
				}
				if ( possible ) {
					buttons.push( button( state.waiting ? label : state.suggestion ? __( 'Generate again', 'brain-alt-text' ) : __( 'Generate alt text', 'brain-alt-text' ), generate, 'button bat-generate' ) );
				}
				if ( null !== previous ) {
					buttons.push( button( __( 'Undo', 'brain-alt-text' ), () => {
						target.value = previous;
						target.dispatchEvent( new Event( 'change', { bubbles: true } ) );
						previous = null;
						say( __( 'The previous text is back.', 'brain-alt-text' ) );
						render();
						target.focus();
					}, 'button-link' ) );
				}
			} else if ( state.suggestion ) {
				buttons.push( button( __( 'Review', 'brain-alt-text' ), () => open( state.suggestion ), 'button button-primary' ) );
			} else {
				if ( possible ) {
					buttons.push( button( 'popup' === mode && ! state.waiting ? __( 'Generate alt text', 'brain-alt-text' ) : label, generate, 'button bat-generate' ) );
				}
				if ( 'list' === mode && ! state.mark ) {
					buttons.push( button( state.alt.trim() ? __( 'Edit', 'brain-alt-text' ) : __( 'Write', 'brain-alt-text' ), () => open( state.alt ), 'button-link' ) );
					if ( ! state.alt.trim() && ! state.busy ) {
						buttons.push( button( __( 'Decorative', 'brain-alt-text' ), () => change( 'mark', { mark: 'decorative', marked: true }, __( 'Marked as decorative. It needs no alt text.', 'brain-alt-text' ) ), 'button-link' ) );
					}
				}
			}
			if ( state.mark && 'field' !== mode ) {
				buttons.push( button( __( 'Remove mark', 'brain-alt-text' ), () => change( 'mark', { mark: state.mark, marked: false }, __( 'The mark was removed.', 'brain-alt-text' ) ), 'button-link' ) );
			}

			parts.push( buttons.length ? element( 'div', { className: 'bat-buttons' }, ...buttons ) : null );
			// In a long list the reason would be repeated in every row, so only the places for one image show it.
			if ( state.note && ( 'list' !== mode || ! state.link || state.busy ) ) {
				parts.push(
					element( 'p', { className: 'bat-note' }, state.note, state.link && ' ', state.link && element( 'a', { href: state.link, textContent: __( 'Connect a provider', 'brain-alt-text' ) } ) )
				);
			}
			if ( 'field' !== mode ? 'popup' === mode && state.can && ! state.suggestion && ! message : state.can && null === previous && ! message ) {
				parts.push( element( 'p', { className: 'bat-note', textContent: __( 'Sends a reduced copy of the image to your AI provider. This may be billed.', 'brain-alt-text' ) } ) );
			}
			return parts;
		}

		function render() {
			root.classList.toggle( 'is-working', '' !== working );
			body.replaceChildren( ...( 'edit' === view ? editor() : idle() ).filter( Boolean ) );
			status.textContent = working || message;
			status.classList.toggle( 'is-error', failed && '' === working );
		}

		render();
		return {
			id: state.id,
			isBusy: () => state.busy,
			// Do not redraw while someone uses this cell.
			update( next ) {
				if ( 'idle' === view && '' === working ) {
					state = next;
					render();
				}
			},
		};
	}

	// On a site without WP-Cron, continues the bulk action this person just started.
	let sending = false;
	async function work() {
		if ( sending || ! document.querySelector( '[data-bat-work]' ) ) {
			return;
		}
		sending = true;
		try {
			await wp.apiFetch( { path: 'brain-alt-text/v1/queue/work', method: 'POST' } );
		} catch ( error ) {
			document.querySelector( '[data-bat-work]' ).removeAttribute( 'data-bat-work' );
		}
		sending = false;
	}

	// Follows background work while the page is visible.
	async function poll() {
		const busy = lists.filter( ( item ) => item.isBusy() );
		if ( busy.length ) {
			work();
		}
		if ( busy.length && ! document.hidden ) {
			try {
				const states = await load( busy.map( ( item ) => item.id ) );
				states.forEach( ( state ) => busy.find( ( item ) => item.id === state.id ).update( state ) );
			} catch ( error ) {
				return;
			}
		}
		if ( lists.some( ( item ) => item.isBusy() ) ) {
			setTimeout( poll, POLL_INTERVAL );
		}
	}

	function start() {
		document.querySelectorAll( '.bat-control[data-state]' ).forEach( ( root ) => {
			const state = JSON.parse( root.dataset.state );
			if ( 'field' !== root.dataset.mode ) {
				lists.push( control( root, state, { mode: 'list' } ) );
				return;
			}
			const target = document.getElementById( 'attachment_alt' );
			if ( ! target ) {
				root.remove();
				return;
			}
			// WordPress has no hook below this field.
			target.after( root );
			control( root, state, { mode: 'field', target } );
		} );
		poll();
	}

	// Adds the control below the alt text field in the media popup.
	function extendPopup() {
		const Details = wp.media && wp.media.view && wp.media.view.Attachment && wp.media.view.Attachment.Details;
		if ( ! Details ) {
			return;
		}
		const render = Details.prototype.render;
		Details.prototype.render = function () {
			render.apply( this, arguments );
			const setting = this.el.querySelector( '.setting[data-setting="alt"]' );
			const id = this.model.get( 'id' );
			if ( setting && id && 'image' === this.model.get( 'type' ) && this.model.get( 'nonces' ) && this.model.get( 'nonces' ).update ) {
				if ( ! this.brainAltText || this.brainAltText.id !== id ) {
					const root = element( 'div', { className: 'bat-control' } );
					this.brainAltText = { id, root };
					load( [ id ] )
						.then( ( [ state ] ) => {
							if ( state ) {
								control( root, state, {
									mode: 'popup',
									saved: ( alt ) => {
										this.model.set( 'alt', alt );
										const field = this.el.querySelector( '.setting[data-setting="alt"] textarea' );
										if ( field ) {
											field.value = alt;
										}
									},
								} );
							}
						} )
						.catch( () => root.remove() );
				}
				const help = this.el.querySelector( '#alt-text-description' );
				( help || setting ).after( this.brainAltText.root );
			}
			return this;
		};
	}

	extendPopup();
	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
} )( window.wp );
