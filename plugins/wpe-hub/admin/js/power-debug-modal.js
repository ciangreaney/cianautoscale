/**
 * WP Engine Hub - Debug Modal JavaScript
 *
 * Handles open/close of the WPE debug modal triggered from the admin bar.
 *
 * @package WPE_Hub
 */

/* global document */

( function () {
	'use strict';

	const overlay = document.getElementById( 'power-debug-modal' );
	if ( ! overlay ) {
		return;
	}

	const FOCUSABLE_SELECTOR =
		'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

	let lastFocused = null;

	function getFocusable() {
		const nodes = overlay.querySelectorAll( FOCUSABLE_SELECTOR );
		const visible = [];
		let i;
		for ( i = 0; i < nodes.length; i++ ) {
			const node = nodes[ i ];
			if (
				node.offsetParent !== null ||
				node.getClientRects().length > 0
			) {
				visible.push( node );
			}
		}
		return visible;
	}

	function openModal() {
		lastFocused = document.activeElement;
		overlay.classList.remove( 'wpe-modal-hidden' );
		document.body.classList.add( 'wpe-modal-open' );

		const focusable = getFocusable();
		if ( focusable.length > 0 ) {
			focusable[ 0 ].focus();
		} else if ( closeBtn ) {
			closeBtn.focus();
		}
	}

	function closeModal() {
		overlay.classList.add( 'wpe-modal-hidden' );
		document.body.classList.remove( 'wpe-modal-open' );

		if ( lastFocused && typeof lastFocused.focus === 'function' ) {
			lastFocused.focus();
		}
		lastFocused = null;
	}

	/* Admin bar debug button — open modal on click */
	const debugBarItem = document.getElementById( 'wp-admin-bar-power-debug' );
	if ( debugBarItem ) {
		debugBarItem.addEventListener( 'click', function ( e ) {
			e.preventDefault();
			openModal();
		} );
	}

	/* Close button (X) */
	const closeBtn = document.getElementById( 'power-debug-modal-close' );
	if ( closeBtn ) {
		closeBtn.addEventListener( 'click', closeModal );
	}

	/* Footer close button */
	const footerCloseBtn = overlay.querySelector(
		'.power-debug-modal-close-btn'
	);
	if ( footerCloseBtn ) {
		footerCloseBtn.addEventListener( 'click', closeModal );
	}

	/* Top-level modal tabs: Hub | Knowledge Base | Coworker */
	const tabButtons = overlay.querySelectorAll( '[data-power-debug-tab]' );
	const tabPanels = overlay.querySelectorAll( '.power-debug-panel' );

	function switchTab( tabId ) {
		for ( const button of tabButtons ) {
			const active = button.dataset.powerDebugTab === tabId;
			button.classList.toggle(
				'power-debug-tabs__tab--active',
				active
			);
			button.setAttribute(
				'aria-selected',
				active ? 'true' : 'false'
			);
		}
		for ( const panel of tabPanels ) {
			const active = panel.id === 'power-debug-panel-' + tabId;
			panel.classList.toggle( 'power-debug-panel--active', active );
			panel.hidden = ! active;
		}
	}

	for ( const button of tabButtons ) {
		button.addEventListener( 'click', function () {
			const tabId = button.dataset.powerDebugTab || 'hub';
			switchTab( tabId );
			if ( tabId === 'coworker' ) {
				document.dispatchEvent(
					new CustomEvent( 'power-debug-coworker-tab', {
						bubbles: true,
					} )
				);
			}
		} );
	}

	/* Click on overlay backdrop */
	overlay.addEventListener( 'click', function ( e ) {
		if ( e.target === overlay ) {
			closeModal();
		}
	} );

	/* Escape key + focus trap */
	document.addEventListener( 'keydown', function ( e ) {
		if ( overlay.classList.contains( 'wpe-modal-hidden' ) ) {
			return;
		}

		if ( e.key === 'Escape' ) {
			closeModal();
			return;
		}

		if ( e.key === 'Tab' ) {
			const focusable = getFocusable();
			if ( focusable.length === 0 ) {
				return;
			}

			const first = focusable[ 0 ];
			const last = focusable[ focusable.length - 1 ];
			// If focus has drifted outside the modal, pull it back in — there is
			// no native <dialog> containment here, only this trap.
			const inside = overlay.contains( document.activeElement );

			if ( e.shiftKey ) {
				if ( document.activeElement === first || ! inside ) {
					e.preventDefault();
					last.focus();
				}
			} else if ( document.activeElement === last || ! inside ) {
				e.preventDefault();
				first.focus();
			}
		}
	} );
} )();
