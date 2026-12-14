/**
 * Landing A/B Test — admin-side progressive enhancements.
 *
 * -----------------------------------------------------------------------------
 *  What this file does
 * -----------------------------------------------------------------------------
 *  Three small, independent features. Each is wrapped in its own init()
 *  function and no-ops if its target DOM is missing, so adding/removing
 *  features in the PHP templates never breaks the others.
 *
 *    1. Country picker       — turns every <select multiple> inside a
 *                              .lab-variant-field--countries wrapper into a
 *                              searchable, chip-style dropdown. The real
 *                              <select> stays in the DOM (visually hidden)
 *                              so the form submits normally.
 *
 *    2. Live permalink chip  — when the admin changes the Variant A/B page
 *                              dropdown, update the preview chip beneath it
 *                              without waiting for a save. The chip URL
 *                              comes from the `data-url` attribute that the
 *                              PHP template writes into each <option>.
 *
 *    3. Duplicate warning    — compares the three page selects (Original /
 *                              Variant A / Variant B) on any change and
 *                              shows a red warning box when they conflict.
 *                              The server still validates on save; this is
 *                              purely a courtesy to catch the problem
 *                              earlier.
 *
 * -----------------------------------------------------------------------------
 *  No framework, no dependencies
 * -----------------------------------------------------------------------------
 *  Plain vanilla JS so there's nothing to transpile, no npm install, no
 *  build step. WordPress Plugin Directory guideline #8 forbids loading
 *  code from CDNs at runtime, so every byte here lives in the plugin.
 *
 * -----------------------------------------------------------------------------
 *  Runtime config (populated by wp_localize_script)
 * -----------------------------------------------------------------------------
 *  The PHP enqueue hands over translatable strings via window.labtAdmin.
 *  We read them defensively so a missing property never throws.
 *
 * @package Landing_AB_Test
 */
(function () {
	'use strict';

	// Shorthand to the i18n bag, with safe defaults for every string.
	// Called lazily so wp_localize_script's inline script has definitely run.
	function i18n() {
		var bag = (window.labtAdmin && window.labtAdmin.i18n) || {};
		return {
			search:           bag.search           || 'Search countries…',
			noMatch:          bag.noMatch          || 'No countries match',
			selectCountries:  bag.selectCountries  || 'Select countries…',
			filterPages:      bag.filterPages      || 'Type to filter pages…',
			remove:           bag.remove           || 'Remove',
			view:             bag.view             || 'View ↗',
		};
	}

	// Run after the DOM is parsed. `defer` on the <script> tag already
	// guarantees this, but the listener is belt-and-braces in case the
	// enqueue order ever changes.
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}

	function init() {
		initCountryPickers();
		initLivePermalink();
		initDuplicateWarning();
		initPreviewLinks();
		initChangeMode();
		initStopDialog();
		initCopyButtons();
		initPageSearch();
		initAutoSubmit();
	}

	/* ========================================================================
	 *  1. COUNTRY PICKER
	 * ========================================================================
	 *  Finds every <select multiple> inside a .lab-variant-field--countries
	 *  wrapper and augments it with a chip-style dropdown. The native select
	 *  is kept in the DOM (hidden via CSS) so the form submission still works
	 *  — this is the "progressive enhancement" approach: no JS → fall back
	 *  to the browser's own listbox.
	 * ========================================================================
	 */

	function initCountryPickers() {
		var selects = document.querySelectorAll( '.lab-variant-field--countries select[multiple]' );
		Array.prototype.forEach.call( selects, buildCountryPicker );
	}

	/**
	 * Builds the chip-style UI around a single <select multiple>.
	 *
	 * DOM shape it creates (sibling of the native select):
	 *
	 *   .lab-countrybox
	 *     button.lab-countrybox__trigger       (click to toggle panel)
	 *       span.lab-countrybox__chips         (selected chips OR placeholder)
	 *       span.lab-countrybox__caret         (▾)
	 *     div.lab-countrybox__panel            (absolute-positioned dropdown)
	 *       input.lab-countrybox__search       (live filter)
	 *       div.lab-countrybox__list           (checkbox items)
	 *         label.lab-countrybox__item * N
	 *       div.lab-countrybox__empty          ("No countries match")
	 *
	 * Interaction summary:
	 *   - Click trigger          → toggle panel
	 *   - Click item checkbox    → flip the native <option>.selected
	 *   - Click chip's ✕         → deselect + re-sync UI, don't open panel
	 *   - Type in search         → hide non-matching items
	 *   - Click outside panel    → close
	 *   - Escape key             → close + focus trigger
	 *
	 * @param {HTMLSelectElement} nativeSelect The native <select multiple>.
	 */
	function buildCountryPicker( nativeSelect ) {
		var strings = i18n();

		// 1. Hide the native control. We don't use display:none because some
		// screen readers won't follow focus to the chips if the underlying
		// select is "not rendered"; instead we use the tiny-invisible trick.
		nativeSelect.classList.add( 'lab-countrybox-native-hidden' );
		nativeSelect.setAttribute( 'aria-hidden', 'true' );
		nativeSelect.tabIndex = -1;

		// 2. Build the wrapper + trigger + panel skeleton.
		var wrapper = document.createElement( 'div' );
		wrapper.className = 'lab-countrybox';

		var trigger = document.createElement( 'button' );
		trigger.type = 'button';
		trigger.className = 'lab-countrybox__trigger';
		trigger.setAttribute( 'aria-expanded', 'false' );
		trigger.setAttribute( 'aria-haspopup', 'listbox' );

		var chips = document.createElement( 'span' );
		chips.className = 'lab-countrybox__chips';

		var caret = document.createElement( 'span' );
		caret.className = 'lab-countrybox__caret';
		caret.setAttribute( 'aria-hidden', 'true' );
		caret.textContent = '▾';

		trigger.appendChild( chips );
		trigger.appendChild( caret );

		var panel = document.createElement( 'div' );
		panel.className = 'lab-countrybox__panel';
		panel.hidden = true;

		var search = document.createElement( 'input' );
		search.type = 'text';
		search.className = 'lab-countrybox__search';
		search.placeholder = strings.search;
		search.setAttribute( 'aria-label', strings.search );

		var list = document.createElement( 'div' );
		list.className = 'lab-countrybox__list';
		list.setAttribute( 'role', 'listbox' );
		list.setAttribute( 'aria-multiselectable', 'true' );

		var empty = document.createElement( 'div' );
		empty.className = 'lab-countrybox__empty';
		empty.textContent = strings.noMatch;
		empty.hidden = true;

		panel.appendChild( search );
		panel.appendChild( list );
		panel.appendChild( empty );

		wrapper.appendChild( trigger );
		wrapper.appendChild( panel );

		// Insert the wrapper BEFORE the native select so visual order is:
		// [new UI] → [hidden native select].
		nativeSelect.parentNode.insertBefore( wrapper, nativeSelect );

		// 3. Build one item per <option> and remember a code→option map
		// so chip-remove clicks can find the option quickly.
		var optionByValue = {};
		Array.prototype.forEach.call( nativeSelect.options, function ( opt ) {
			optionByValue[ opt.value ] = opt;

			var item = document.createElement( 'label' );
			item.className = 'lab-countrybox__item';
			item.setAttribute( 'role', 'option' );

			var check = document.createElement( 'input' );
			check.type = 'checkbox';
			check.value = opt.value;
			check.checked = opt.selected;

			var label = document.createElement( 'span' );
			label.className = 'lab-countrybox__item-label';
			label.textContent = opt.textContent;

			item.appendChild( check );
			item.appendChild( label );
			list.appendChild( item );

			check.addEventListener( 'change', function () {
				opt.selected = check.checked;
				renderChips();
				// Downstream listeners (e.g. a future "overlap A/B warning")
				// can react to the real select changing.
				nativeSelect.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			} );
		} );

		// 4. Chip rendering — drops in placeholder, chips, "+N more" counter.
		var CHIP_LIMIT = 4; // show at most this many chips before collapsing to "+N"

		function renderChips() {
			chips.innerHTML = '';

			var selected = Array.prototype.filter.call(
				nativeSelect.options,
				function ( o ) { return o.selected; }
			);

			if ( selected.length === 0 ) {
				var placeholder = document.createElement( 'span' );
				placeholder.className = 'lab-countrybox__placeholder';
				placeholder.textContent = strings.selectCountries;
				chips.appendChild( placeholder );
				return;
			}

			selected.slice( 0, CHIP_LIMIT ).forEach( function ( opt ) {
				var chip = document.createElement( 'span' );
				chip.className = 'lab-countrybox__chip';

				var chipText = document.createElement( 'span' );
				chipText.className = 'lab-countrybox__chip-text';
				chipText.textContent = opt.textContent;

				var removeBtn = document.createElement( 'button' );
				removeBtn.type = 'button';
				removeBtn.className = 'lab-countrybox__chip-remove';
				removeBtn.setAttribute( 'aria-label', strings.remove + ' ' + opt.textContent );
				removeBtn.textContent = '×';

				removeBtn.addEventListener( 'click', function ( e ) {
					// Prevent the click from bubbling up to the trigger and
					// toggling the panel open/closed.
					e.stopPropagation();
					opt.selected = false;

					// Mirror the deselect into the checkbox inside the panel
					// so the two views stay in sync even without a round-trip.
					var cb = list.querySelector( 'input[value="' + cssEscape( opt.value ) + '"]' );
					if ( cb ) { cb.checked = false; }

					renderChips();
					nativeSelect.dispatchEvent( new Event( 'change', { bubbles: true } ) );
				} );

				chip.appendChild( chipText );
				chip.appendChild( removeBtn );
				chips.appendChild( chip );
			} );

			if ( selected.length > CHIP_LIMIT ) {
				var more = document.createElement( 'span' );
				more.className = 'lab-countrybox__more';
				more.textContent = '+' + ( selected.length - CHIP_LIMIT );
				chips.appendChild( more );
			}
		}

		// 5. Open/close logic.
		function openPanel() {
			panel.hidden = false;
			wrapper.classList.add( 'is-open' );
			trigger.setAttribute( 'aria-expanded', 'true' );
			// Defer focus so the panel is painted before the browser
			// scrolls the search field into view.
			setTimeout( function () { search.focus(); }, 0 );
		}

		function closePanel( returnFocus ) {
			panel.hidden = true;
			wrapper.classList.remove( 'is-open' );
			trigger.setAttribute( 'aria-expanded', 'false' );
			if ( returnFocus ) { trigger.focus(); }
		}

		trigger.addEventListener( 'click', function () {
			if ( panel.hidden ) { openPanel(); } else { closePanel(); }
		} );

		// Click outside = close. Attached to document but filtered by
		// `wrapper.contains()` so we don't leak events across pickers.
		document.addEventListener( 'click', function ( e ) {
			if ( ! panel.hidden && ! wrapper.contains( e.target ) ) {
				closePanel();
			}
		} );

		// ESC to close (focused inside the panel).
		panel.addEventListener( 'keydown', function ( e ) {
			if ( e.key === 'Escape' ) { closePanel( true ); }
		} );

		// 6. Search filter — case-insensitive substring match on label text.
		search.addEventListener( 'input', function () {
			var query = search.value.trim().toLowerCase();
			var visible = 0;
			Array.prototype.forEach.call( list.children, function ( item ) {
				var text = item.textContent.toLowerCase();
				var hit = ! query || text.indexOf( query ) !== -1;
				item.classList.toggle( 'lab-countrybox__item--hidden', ! hit );
				if ( hit ) { visible++; }
			} );
			empty.hidden = visible > 0;
		} );

		// 7. Initial render from the saved state.
		renderChips();
	}

	/* ========================================================================
	 *  2. LIVE PERMALINK CHIP
	 * ========================================================================
	 *  When the admin picks a new page in Variant A or B, update the preview
	 *  chip beneath the dropdown without waiting for a save. URL comes from
	 *  the `data-url` attribute on each <option> (rendered by the PHP view).
	 * ========================================================================
	 */

	function initLivePermalink() {
		[ 'a', 'b' ].forEach( function ( slug ) {
			var select = document.getElementById( 'variant_' + slug + '_page_id' );
			if ( ! select ) { return; }
			select.addEventListener( 'change', function () {
				updatePermalinkChip( select );
			} );
		} );
	}

	/**
	 * Swaps / creates / removes the permalink chip for a variant field.
	 *
	 * @param {HTMLSelectElement} select The variant A/B page dropdown.
	 */
	function updatePermalinkChip( select ) {
		var field = select.closest( '.lab-variant-field' );
		if ( ! field ) { return; }

		var selectedOpt = select.options[ select.selectedIndex ];
		var url = selectedOpt ? ( selectedOpt.getAttribute( 'data-url' ) || '' ) : '';

		// There may already be either a chip (from a previous save) or a
		// description hint. We always remove the description if a URL is
		// present, and we keep the chip in sync with the selection.
		var existingChip = field.querySelector( '.lab-page-preview' );
		var existingDesc = field.querySelector( '.description' );

		if ( url ) {
			if ( existingDesc ) { existingDesc.remove(); }

			if ( existingChip ) {
				// Update the two live spots inside the existing chip.
				var permSpan = existingChip.querySelector( '.lab-permalink' );
				var viewLink = existingChip.querySelector( '.lab-view-link' );
				if ( permSpan ) {
					permSpan.textContent = url;
					permSpan.title = url;
				}
				if ( viewLink ) { viewLink.href = url; }
				return;
			}

			// No chip yet — build one.
			var chip = document.createElement( 'div' );
			chip.className = 'lab-page-preview';

			var perm = document.createElement( 'span' );
			perm.className = 'lab-permalink';
			perm.textContent = url;
			perm.title = url;

			var link = document.createElement( 'a' );
			link.className = 'lab-view-link';
			link.href = url;
			link.target = '_blank';
			link.rel = 'noopener';
			link.textContent = i18n().view;

			chip.appendChild( perm );
			chip.appendChild( link );
			field.appendChild( chip );
		} else {
			// No URL (admin selected "— Select —") — drop the chip. We don't
			// bother rebuilding the server-rendered description text because
			// the user is now mid-edit, not expecting the hint back.
			if ( existingChip ) { existingChip.remove(); }
		}
	}

	/* ========================================================================
	 *  3. DUPLICATE WARNING
	 * ========================================================================
	 *  Watches Original / Variant A / Variant B selects and reveals the
	 *  hidden warning div when any two refer to the same page.
	 *
	 *  Rules:
	 *    - Variant A/B must both be > 0 and distinct to count as a conflict.
	 *    - Original uses value -1 ("unset" sentinel from the UI) which means
	 *      "not picked yet" — we DON'T warn in that case.
	 *    - Original uses value 0 (= Home Page). If Variant A or B also == 0
	 *      we'd warn, but 0 is only a valid value for Original (variants
	 *      start at > 0), so the check is naturally safe.
	 * ========================================================================
	 */

	function initDuplicateWarning() {
		var warning = document.getElementById( 'lab-duplicate-warning' );
		if ( ! warning ) { return; }

		var ids = [ 'original_page_id', 'variant_a_page_id', 'variant_b_page_id' ];
		var selects = ids.map( function ( id ) {
			return document.getElementById( id );
		} ).filter( Boolean );

		if ( selects.length < 3 ) { return; }

		function check() {
			var original = parseInt( selects[ 0 ].value, 10 );
			var a        = parseInt( selects[ 1 ].value, 10 );
			var b        = parseInt( selects[ 2 ].value, 10 );

			var conflict =
				// A and B both chosen and the same
				( a > 0 && b > 0 && a === b ) ||
				// Original picked (>= 0) and matches A (> 0)
				( original >= 0 && a > 0 && original === a ) ||
				// Original picked (>= 0) and matches B (> 0)
				( original >= 0 && b > 0 && original === b );

			warning.hidden = ! conflict;
		}

		selects.forEach( function ( s ) {
			s.addEventListener( 'change', check );
		} );

		// Initial check so a server-rendered conflict shows immediately.
		check();
	}

	/* ========================================================================
	 *  4. ADMIN PREVIEW LINK BUILDERS (Phase 6)
	 * ========================================================================
	 *  Two dropdowns in the Admin Tools section — one for variant, one for
	 *  country — each paired with an "Open preview" link. Picking a value
	 *  activates the link and sets its href to the Original URL with the
	 *  corresponding query parameter appended.
	 *
	 *  The link starts with `.disabled` + aria-disabled="true" and no useful
	 *  href. CSS makes it visually muted and pointer-events:none, so a mis-
	 *  click on the empty "— Select —" value doesn't open "#" in a new tab.
	 * ========================================================================
	 */

	/* ========================================================================
	 * Changing a RUNNING test
	 * ------------------------------------------------------------------------
	 * When a test is running and the admin changes what it tests (pages,
	 * method, or — in geo mode — countries), reveal the choice between
	 * "start a new test" (default) and "keep collecting". Mirrors
	 * LABT_Campaigns::setup_changed() on the server. Renaming alone does not
	 * count as a change.
	 * ======================================================================== */
	function initChangeMode() {
		var box  = document.getElementById( 'lab-change-mode' );
		var form = document.getElementById( 'lab-main-form' );
		if ( ! box || ! form ) { return; }

		function value( id ) {
			var el = document.getElementById( id );
			return el ? el.value : '';
		}
		function countries( name ) {
			var el = form.querySelector( 'select[name="' + name + '[]"]' );
			if ( ! el ) { return ''; }
			return Array.prototype.filter.call( el.options, function ( o ) { return o.selected; } )
				.map( function ( o ) { return o.value; } )
				.sort()
				.join( ',' );
		}
		function snapshot() {
			return {
				pages:   [ value( 'original_page_id' ), value( 'variant_a_page_id' ), value( 'variant_b_page_id' ) ].join( '|' ),
				method:  value( 'redirection_method' ),
				countries: countries( 'variant_a_countries' ) + '|' + countries( 'variant_b_countries' ),
			};
		}

		var initial = snapshot();

		function check() {
			var now     = snapshot();
			var geo     = ( now.method === 'geo' || initial.method === 'geo' );
			var changed = now.pages !== initial.pages ||
				now.method !== initial.method ||
				( geo && now.countries !== initial.countries );
			box.hidden = ! changed;
		}

		form.addEventListener( 'change', check );
		check();
	}

	/**
	 * "Copy" buttons: data-lab-copy="<id of element whose text to copy>".
	 */
	function initCopyButtons() {
		document.querySelectorAll( '[data-lab-copy]' ).forEach( function ( button ) {
			var label = button.textContent;
			button.addEventListener( 'click', function () {
				var source = document.getElementById( button.getAttribute( 'data-lab-copy' ) );
				if ( ! source ) { return; }
				var text = source.textContent;
				var done = function () {
					button.textContent = button.getAttribute( 'data-lab-copied' ) || 'Copied';
					setTimeout( function () { button.textContent = label; }, 1500 );
				};
				if ( navigator.clipboard && window.isSecureContext ) {
					navigator.clipboard.writeText( text ).then( done, function () { selectText( source ); } );
				} else {
					// http:// admin (e.g. local sites): select it so Ctrl/Cmd+C works.
					selectText( source );
				}
			} );
		} );
	}

	function selectText( node ) {
		var range = document.createRange();
		range.selectNodeContents( node );
		var sel = window.getSelection();
		sel.removeAllRanges();
		sel.addRange( range );
	}

	/**
	 * Long page lists get a filter box above the dropdown. Typing narrows
	 * the options; the selected page and the "— Select —" / Home Page
	 * entries always stay, so the saved choice never changes by filtering.
	 */
	var PAGE_SEARCH_MIN = 15;

	/**
	 * <select data-lab-autosubmit>: apply the choice straight away (Analytics
	 * time range). The form's own button stays for browsers without JS;
	 * with JS it is hidden because it has nothing left to do.
	 */
	function initAutoSubmit() {
		document.querySelectorAll( 'select[data-lab-autosubmit]' ).forEach( function ( select ) {
			var form = select.form;
			if ( ! form ) {
				return;
			}
			form.querySelectorAll( 'input[type="submit"], button[type="submit"]' ).forEach( function ( button ) {
				button.hidden = true;
			} );
			select.addEventListener( 'change', function () {
				form.submit();
			} );
		} );
	}

	function initPageSearch() {
		document.querySelectorAll( 'select.lab-page-select' ).forEach( function ( select ) {
			if ( select.options.length < PAGE_SEARCH_MIN ) { return; }

			var all    = Array.prototype.slice.call( select.options );
			var search = document.createElement( 'input' );
			search.type        = 'search';
			search.className   = 'lab-page-search';
			search.placeholder = i18n().filterPages;
			search.setAttribute( 'aria-label', i18n().filterPages );
			select.parentNode.insertBefore( search, select );

			search.addEventListener( 'input', function () {
				var q        = search.value.trim().toLowerCase();
				var selected = select.value;
				var frag     = document.createDocumentFragment();
				all.forEach( function ( opt ) {
					var keep = ! q
						|| opt.value === selected
						|| opt.value === '0' || opt.value === '-1'
						|| opt.textContent.toLowerCase().indexOf( q ) !== -1;
					if ( keep ) { frag.appendChild( opt ); }
				} );
				while ( select.firstChild ) { select.removeChild( select.firstChild ); }
				select.appendChild( frag );
				select.value = selected;
			} );
		} );
	}

	function initPreviewLinks() {
		bindPreviewLink( 'lab-preview-variant', 'lab-preview-variant-link', 'lab_preview_variant' );
		bindPreviewLink( 'lab-preview-country', 'lab-preview-country-link', 'lab_preview_country' );
	}

	/**
	 * Binds a <select> to an <a> so the link's href stays in sync with the
	 * selected value. Appends `?queryParam=value` (or `&queryParam=value`
	 * if the base URL already has a querystring) to the data-original-url.
	 *
	 * @param {string} selectId   DOM id of the <select>.
	 * @param {string} linkId     DOM id of the <a>.
	 * @param {string} queryParam The query parameter name to append.
	 */
	function bindPreviewLink( selectId, linkId, queryParam ) {
		var select = document.getElementById( selectId );
		var link   = document.getElementById( linkId );
		if ( ! select || ! link ) { return; }

		var baseUrl = link.getAttribute( 'data-original-url' ) || '';

		function refresh() {
			var value = select.value;
			if ( value && baseUrl ) {
				// Preserve any existing querystring on the Original URL.
				var joiner = baseUrl.indexOf( '?' ) >= 0 ? '&' : '?';
				link.href  = baseUrl + joiner + queryParam + '=' + encodeURIComponent( value );
				link.classList.remove( 'disabled' );
				link.setAttribute( 'aria-disabled', 'false' );
			} else {
				link.href = '#';
				link.classList.add( 'disabled' );
				link.setAttribute( 'aria-disabled', 'true' );
			}
		}

		select.addEventListener( 'change', refresh );

		// Extra belt-and-braces: a click on the link while the select is
		// still on its blank default must NOT navigate anywhere.
		link.addEventListener( 'click', function ( e ) {
			if ( link.classList.contains( 'disabled' ) ) {
				e.preventDefault();
			}
		} );

		refresh();
	}

	/* ========================================================================
	 *  Utilities
	 * ========================================================================
	 */

	/**
	 * Minimal polyfill for CSS.escape() — needed for building attribute
	 * selectors in older Chromium (unlikely in wp-admin, but cheap insurance).
	 *
	 * @param {string} value
	 * @returns {string}
	 */
	function cssEscape( value ) {
		if ( window.CSS && typeof window.CSS.escape === 'function' ) {
			return window.CSS.escape( value );
		}
		// Replace any character that's not a safe ASCII identifier char
		// with its Unicode escape. Good enough for ISO country codes.
		return String( value ).replace( /[^a-zA-Z0-9_-]/g, function ( ch ) {
			return '\\' + ch.charCodeAt( 0 ).toString( 16 ) + ' ';
		} );
	}


	/**
	 * "Stop test" opens a dialog with the live numbers and an optional
	 * winner / notes. Browsers without <dialog> get a plain confirm().
	 */
	function initStopDialog() {
		document.querySelectorAll( '[data-lab-stop-dialog]' ).forEach( function ( button ) {
			button.addEventListener( 'click', function ( event ) {
				var dialog = document.getElementById( button.getAttribute( 'data-lab-stop-dialog' ) );
				if ( dialog && typeof dialog.showModal === 'function' ) {
					event.preventDefault();
					dialog.showModal();
					return;
				}
				if ( ! window.confirm( button.getAttribute( 'data-lab-confirm' ) ) ) {
					event.preventDefault();
				}
			} );
		} );
		document.querySelectorAll( '[data-lab-dialog-close]' ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				var dialog = button.closest( 'dialog' );
				if ( dialog ) {
					dialog.close();
				}
			} );
		} );
	}

})();
