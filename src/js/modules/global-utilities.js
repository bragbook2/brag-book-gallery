import BRAGbookGalleryApp from './main-app.js';
import Carousel from './carousel.js';
import { NudityWarningManager, PhoneFormatter, escapeHtml, fetchWithFreshNonce, scrollBehavior } from './utilities.js';

/**
 * Global utility functions for the BRAG book Gallery
 * Contains grid layout management, procedure filtering, case loading, and image handling
 */

/**
 * Procedure referrer tracking for combo procedures
 * Stores which procedure page the user came from to correctly handle navigation
 */

/**
 * Store the current procedure context when user clicks a case card
 * This allows combo procedures to navigate back to the correct procedure
 */
window.storeProcedureReferrer = function(procedureSlug, procedureName, procedureUrl, procedureId, termId, caseId, caseWpId, providerSlug, providerId) {
	// Capture any active provider filter so the case page can navigate within the
	// provider. When callers don't pass it explicitly, read it from the current
	// view so every capture path (grid, carousel, archive) benefits automatically.
	const providerContext = getActiveProviderContext();
	const resolvedProviderSlug = (providerSlug !== undefined && providerSlug !== null) ? providerSlug : providerContext.slug;
	const resolvedProviderId = (providerId !== undefined && providerId !== null) ? providerId : providerContext.id;

	// A provider archive has no procedure in its URL, so callers reading the path
	// pick up the provider slug instead. The procedure filter's selection, if any,
	// is the real procedure scope there, and the term id belongs to no procedure.
	if (getProviderArchiveSlug()) {
		procedureSlug = getActiveProcedureFilterSlug();
		procedureName = procedureSlug;
		termId = null;
		procedureId = null;
	}

	// Provider context navigates on its own, so a procedure is not required.
	if (!procedureSlug && !resolvedProviderSlug && !resolvedProviderId) return;

	const referrer = {
		'slug': procedureSlug,
		'name': procedureName || procedureSlug,
		'url': procedureUrl || window.location.href,
		'case-id': caseId || null,
		'case-wp-id': caseWpId || null,
		'procedure-id': procedureId || null,
		'term-id': termId || null,
		'provider-slug': resolvedProviderSlug || null,
		'provider-id': resolvedProviderId || null,
		'timestamp': Date.now()
	};

	localStorage.setItem('brag-book-gallery-procedure-referrer', JSON.stringify(referrer));
};

/**
 * Read the active provider filter context from the current view.
 *
 * An empty slug/id means no provider filter is applied, which resets navigation
 * to the default procedure behaviour.
 *
 * @returns {{slug: string, id: string}}
 */
function getActiveProviderContext() {
	// Provider archive: every case listed belongs to this provider. The member
	// id rides along with the slug so navigation still resolves the provider if
	// the slug ever fails to match a term.
	const archive = getProviderArchiveElement();
	if (archive && archive.dataset.providerSlug) {
		return { slug: archive.dataset.providerSlug, id: archive.dataset.providerId || '' };
	}

	// Interactive provider dropdown: the active option carries the slug
	// (empty for the "All Providers" reset option). The procedure-mode copy of
	// the same widget is skipped: its options are procedures, not providers.
	const activeOption = document.querySelector('.brag-book-gallery-provider-filter:not([data-filter-mode="procedure"]) .brag-book-gallery-provider-filter__option.is-active');
	const dropdownSlug = activeOption ? (activeOption.dataset.providerSlug || '') : '';
	if (dropdownSlug) {
		return { slug: dropdownSlug, id: (activeOption && activeOption.dataset.providerId) || '' };
	}

	// A page reached from a provider (?provider={slug}) keeps it, unless a
	// provider dropdown is on the page: then its choice, "All" included, wins.
	if (!document.querySelector('.brag-book-gallery-provider-filter:not([data-filter-mode="procedure"])')) {
		const urlSlug = new URLSearchParams(window.location.search).get('provider');
		if (urlSlug) {
			return { slug: urlSlug, id: '' };
		}
	}

	// Server-rendered provider grid: the wrapper carries the provider API id.
	const proceduresWrapper = document.querySelector('.brag-book-gallery-procedures-wrapper');
	const wrapperId = proceduresWrapper ? (proceduresWrapper.dataset.providerId || '') : '';
	if (wrapperId && wrapperId !== '0') {
		return { slug: '', id: wrapperId };
	}

	return { slug: '', id: '' };
}

/**
 * Provider slug of the current provider archive, if this is one.
 *
 * @returns {string} Provider taxonomy slug, or an empty string.
 */
function getProviderArchiveSlug() {
	const view = getProviderArchiveElement();
	return view ? (view.dataset.providerSlug || '') : '';
}

/**
 * The element carrying the current provider archive's provider.
 *
 * Tiles view carries it on the tiles wrapper; the sidebar view, which a site
 * gets when Procedures View is not set to tiles, carries it on the gallery
 * wrapper. Reading only the first left every non-tiles site without provider
 * navigation.
 *
 * @returns {HTMLElement|null}
 */
function getProviderArchiveElement() {
	return document.querySelector('.brag-book-gallery-tiles-view[data-provider-slug], .brag-book-gallery-wrapper[data-provider-slug]');
}

/**
 * Slug selected in the provider archive's procedure filter, if any.
 *
 * @returns {string} Procedure taxonomy slug, or an empty string for "All".
 */
function getActiveProcedureFilterSlug() {
	const option = document.querySelector('[data-filter-mode="procedure"] .brag-book-gallery-provider-filter__option.is-active');
	return option ? (option.dataset.providerSlug || '') : '';
}

// Exposed so the card click handlers can tell a provider archive from a
// procedure archive before deciding what context a case link needs.
window.bragBookGalleryProviderArchiveSlug = getProviderArchiveSlug;

// Exposed so those handlers can also see a provider that comes from a filter or
// a provider-scoped grid rather than an archive.
window.bragBookGalleryActiveProviderContext = getActiveProviderContext;

/**
 * Add the active provider to a gallery link, so the next page keeps it.
 *
 * @param {HTMLAnchorElement} link Case or next/previous link.
 */
window.bragBookGalleryCarryProvider = function(link) {
	const slug = getActiveProviderContext().slug;
	if (!link || !link.href || !slug) {
		return;
	}
	const url = new URL(link.href, window.location.href);
	url.searchParams.set('provider', slug);
	link.href = url.toString();
};

/**
 * Get the stored procedure referrer
 * @returns {Object|null} Referrer object or null
 */
window.getProcedureReferrer = function() {
	try {
		const stored = localStorage.getItem('brag-book-gallery-procedure-referrer');
		if (!stored) return null;

		const referrer = JSON.parse(stored);

		// Clear referrer if older than 1 hour (stale data)
		const oneHour = 60 * 60 * 1000;
		if (Date.now() - referrer.timestamp > oneHour) {
			localStorage.removeItem('brag-book-gallery-procedure-referrer');
			return null;
		}

		return referrer;
	} catch (e) {
		console.error('Error reading procedure referrer:', e);
		return null;
	}
};

/**
 * Clear the procedure referrer from localStorage
 */
window.clearProcedureReferrer = function() {
	localStorage.removeItem('brag-book-gallery-procedure-referrer');
};

/**
 * Update navigation links based on stored procedure referrer
 * Called on case detail pages to update "Back to Gallery" and next/prev links
 */
window.updateNavigationFromReferrer = function() {
	const referrer = getProcedureReferrer();
	if (!referrer) return;

	// A visitor who came from a provider is browsing one provider's cases, so
	// the filter bar - a gallery picker and filters for the whole library -
	// offers nothing that belongs to that journey.
	if (referrer['provider-slug'] || referrer['provider-id']) {
		document.querySelectorAll('.brag-book-gallery-tiles-filter-bar').forEach((bar) => {
			bar.style.display = 'none';
		});
	}

	// Update "Back to Gallery" button/link URL only (keep text the same)
	const backButton = document.querySelector('.brag-book-gallery-back-link, .brag-book-gallery-back-button, a[href*="/gallery/"][class*="back"]');
	if (backButton && referrer.url) {
		backButton.href = referrer.url;
	}

	// Update next/previous post navigation links, carrying any provider context
	// so navigation stays within the provider the user was browsing.
	updateAdjacentPostLinks(
		referrer.slug,
		referrer['term-id'],
		referrer['provider-slug'],
		referrer['provider-id']
	);
};

/**
 * Update next/previous post links to navigate within the referrer procedure
 * @param {string} procedureSlug - The procedure slug to use for navigation
 * @param {number} termId - The WordPress term ID for the procedure
 * @param {string} [providerSlug] - Active provider taxonomy slug, if any
 * @param {string} [providerId] - Active provider API id, if any
 */
function updateAdjacentPostLinks(procedureSlug, termId, providerSlug, providerId) {
	// Provider context can drive navigation on its own, so only bail when there
	// is neither a procedure nor a provider to navigate within.
	if (!procedureSlug && !providerSlug && !providerId) {
		return;
	}

	// Find next/prev links using the correct selectors
	let nextLink = document.querySelector('.brag-book-gallery-nav-button--next, .brag-book-gallery-next-post, .nav-next a, a[rel="next"]');
	let prevLink = document.querySelector('.brag-book-gallery-nav-button--prev, .brag-book-gallery-prev-post, .nav-previous a, a[rel="prev"]');

	// Get current post ID from the page
	const currentPostId = getCurrentPostId();
	if (!currentPostId) {
		console.error('updateAdjacentPostLinks: Could not find current post ID');
		return;
	}

	// Fetch adjacent cases via AJAX, scoped to the provider when one is active.
	fetchAdjacentCases(procedureSlug, termId, currentPostId, (adjacentCases) => {
		// A failed lookup says nothing about the referrer's scope, so the
		// server-rendered links stay as they are rather than being torn out.
		if (!adjacentCases) {
			return;
		}

		// The server renders no button at either end of the procedure, but
		// provider navigation wraps, so a missing button gets built here rather
		// than dropping the case at an edge it no longer has.
		if (adjacentCases.next && !nextLink) {
			nextLink = createCaseNavButton('next');
		}
		if (adjacentCases.prev && !prevLink) {
			prevLink = createCaseNavButton('prev');
		}

		// The response is the authority on the referrer's scope: the server
		// rendered these buttons from the case's primary procedure, so a
		// direction with no case in scope - a provider holding this one case,
		// for instance - loses its button instead of pointing out of scope.
		applyAdjacentLink(nextLink, adjacentCases.next);
		applyAdjacentLink(prevLink, adjacentCases.prev);
	}, providerSlug, providerId);
}

/**
 * Point a navigation button at a case, or remove it when there is none.
 *
 * @param {HTMLElement|null} link Existing navigation button, if any.
 * @param {string|null} url Case URL for this direction within the referrer scope.
 */
function applyAdjacentLink(link, url) {
	if (!link) {
		return;
	}

	if (!url) {
		link.remove();
		return;
	}

	link.href = url;
	link.style.display = '';
}

/**
 * Build a case navigation button matching the server-rendered markup.
 *
 * @param {'next'|'prev'} direction Which button to build.
 * @returns {HTMLElement|null} The inserted link, or null without a container.
 */
function createCaseNavButton(direction) {
	const container = document.querySelector('.brag-book-gallery-case-nav-buttons');
	if (!container) {
		return null;
	}

	const isNext = direction === 'next';
	const path = isNext
		? 'm560-240-56-58 142-142H160v-80h486L504-662l56-58 240 240-240 240Z'
		: 'M400-240 160-480l240-240 56 58-142 142h486v80H314l142 142-56 58Z';
	const label = isNext ? 'Next case' : 'Previous case';
	const icon = `<svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor"><path d="${path}"></path></svg>`;
	const text = `<span class="sr-only">${label}</span>`;

	const link = document.createElement('a');
	link.className = `brag-book-gallery-nav-button brag-book-gallery-nav-button--${direction}`;
	link.setAttribute('aria-label', label);
	link.innerHTML = isNext ? text + icon : icon + text;

	if (isNext) {
		container.append(link);
	} else {
		container.prepend(link);
	}

	return link;
}

/**
 * Get the current post ID from the page
 * @returns {number|null} Post ID or null
 */
function getCurrentPostId() {
	// Try to get from body class (WordPress adds post-ID class)
	const bodyClasses = document.body.className.match(/postid-(\d+)/);
	if (bodyClasses) return parseInt(bodyClasses[1]);

	// Try to get from data attribute
	const postElement = document.querySelector('[data-post-id]');
	if (postElement) return parseInt(postElement.dataset.postId);

	// Try to get from global WordPress object
	if (window.bragBookGalleryConfig?.postId) {
		return parseInt(window.bragBookGalleryConfig.postId);
	}

	return null;
}

/**
 * Fetch adjacent cases for a specific procedure
 * @param {string} procedureSlug - Procedure slug
 * @param {number} termId - WordPress term ID for the procedure
 * @param {number} currentPostId - Current post ID
 * @param {Function} callback - Callback with adjacent cases data
 * @param {string} [providerSlug] - Active provider taxonomy slug, if any
 * @param {string} [providerId] - Active provider API id, if any
 */
function fetchAdjacentCases(procedureSlug, termId, currentPostId, callback, providerSlug, providerId) {
	// Make AJAX call to WordPress admin-ajax.php
	const formData = new FormData();
	formData.append('action', 'brag_book_get_adjacent_cases');
	if (procedureSlug) {
		formData.append('procedure_slug', procedureSlug);
	}
	if (termId) {
		formData.append('term_id', termId);
	}
	formData.append('post_id', currentPostId);
	if (providerSlug) {
		formData.append('provider_slug', providerSlug);
	}
	if (providerId) {
		formData.append('provider_id', providerId);
	}

	const ajaxUrl = window.bragBookGalleryConfig?.ajaxUrl || '/wp-admin/admin-ajax.php';

	fetch(ajaxUrl, {
		method: 'POST',
		body: formData,
		credentials: 'same-origin'
	})
		.then(response => response.json())
		.then(data => {
			if (data.success && data.data) {
				callback(data.data);
			} else {
				console.error('Failed to fetch adjacent cases:', data);
				console.error('Error details:', data.data || data);
				callback(null);
			}
		})
		.catch(error => {
			console.error('Error fetching adjacent cases:', error);
			callback(null);
		});
}

/**
 * Scroll back to the case card the visitor clicked before leaving for its detail
 * page. The card may sit on a page that only Load More reveals, so more pages are
 * loaded until it appears or the button runs out.
 */
function restoreCasePosition() {
	const referrer = getProcedureReferrer();
	const caseId = referrer && referrer['case-id'];
	if (!caseId || !referrer.url) return;

	// Only the listing the card was clicked on can hold it.
	let referrerPath;
	try {
		referrerPath = new URL(referrer.url, window.location.origin).pathname;
	} catch (e) {
		console.error('restoreCasePosition: invalid referrer url', referrer.url, e);
		return;
	}
	if (referrerPath.replace(/\/$/, '') !== window.location.pathname.replace(/\/$/, '')) return;

	// One restore per return trip; a reload of the listing should not jump again.
	referrer['case-id'] = null;
	localStorage.setItem('brag-book-gallery-procedure-referrer', JSON.stringify(referrer));

	const grid = document.querySelector('.brag-book-gallery-case-grid, .brag-book-gallery-cases-grid');
	if (!grid) return;

	const observer = new MutationObserver(check);

	function check() {
		const card = grid.querySelector(`.brag-book-gallery-case-card[data-case-id="${caseId}"]`);
		if (card) {
			observer.disconnect();
			card.scrollIntoView({ block: 'center' });
			return;
		}
		const button = document.querySelector('.brag-book-gallery-button--load-more');
		// No button, or one hidden because the last page is in: nothing left to load.
		if (!button || button.offsetParent === null) {
			observer.disconnect();
			return;
		}
		// Disabled means a page is in flight; the next mutation re-checks.
		if (!button.disabled) {
			button.click();
		}
	}

	observer.observe(grid, { childList: true });
	check();
}

/**
 * Initialize procedure referrer tracking
 * Sets up click handlers on procedure pages and updates navigation on case pages
 */
function initializeProcedureReferrerTracking() {
	const currentPath = window.location.pathname;

	// A case page is identified by the case detail view it renders, not by its
	// URL: the case slug comes from the API's seoInfo.slug when the account has
	// one, and only falls back to the numeric case id when it does not. Matching
	// digits alone left every SEO-slugged site without referrer navigation.
	if (document.querySelector('.brag-book-gallery-case-detail-view') || currentPath.match(/\/\d+\/?$/)) {
		// Update navigation based on stored referrer
		updateNavigationFromReferrer();
		return;
	}

	// Back on the listing the visitor left from: return them to the card they
	// opened rather than the top of the page.
	restoreCasePosition();

	// Get the gallery slug from config (e.g., 'gallery', 'before-after', etc.)
	const gallerySlug = window.bragBookGalleryConfig?.gallerySlug || 'gallery';

	// Escape special regex characters in the gallery slug
	const escapedGallerySlug = gallerySlug.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

	// Check if we're on a procedure archive page using the dynamic gallery slug
	const procedurePattern = new RegExp(`\\/${escapedGallerySlug}\\/([^\\/]+)\\/?$`);
	const procedureMatch = currentPath.match(procedurePattern);

	// Only proceed if we're actually on a procedure page
	if (!procedureMatch) {
		return;
	}

	const procedureSlug = procedureMatch[1];

	// Get procedure name from page title or heading
	const pageTitle = document.querySelector('.brag-book-gallery-content-title strong');
	const procedureName = pageTitle ? pageTitle.textContent.trim() : procedureSlug;

	// Get procedure ID and term ID from the navigation link that matches this procedure slug
	const procedureNavLink = document.querySelector(`[data-procedure-slug="${procedureSlug}"]`);
	const procedureId = procedureNavLink?.dataset.procedureId || null;
	const termId = procedureNavLink?.dataset.termId || null;

	// Add click handlers to all case card links
	const caseLinks = document.querySelectorAll('.brag-book-gallery-case-permalink, .brag-book-gallery-case-card a[href*="/gallery/"]');

	caseLinks.forEach(link => {
		link.addEventListener('click', (e) => {
			// Get procedure context from the case card
			const caseCard = link.closest('.brag-book-gallery-case-card');
			const cardProcedureId = caseCard?.dataset.currentProcedureId || procedureId;
			const cardTermId = caseCard?.dataset.currentTermId || termId;

			// Store the current procedure as referrer
			storeProcedureReferrer(procedureSlug, procedureName, window.location.href, cardProcedureId, cardTermId);
		});
	});
}

/**
 * Update the gallery grid column layout and save preference
 * @param {number} columns - Number of columns to display (1-4)
 */
window.updateGridLayout = function(columns) {
	const grid = document.querySelector('.brag-book-gallery-case-grid');
	if (!grid) return;

	// Only allow grid changes on desktop devices
	const isDesktop = window.innerWidth >= 1024;
	if (!isDesktop) return; // Mobile/tablet use responsive grid

	// Mark grid as initialized to prevent animation conflicts
	grid.classList.add('grid-initialized');

	// Update grid columns data attribute for CSS grid changes
	grid.setAttribute('data-columns', columns);

	// Update button active states to reflect current selection
	const buttons = document.querySelectorAll('.brag-book-gallery-grid-btn');
	buttons.forEach(btn => {
		const btnCols = parseInt(btn.dataset.columns);
		if (btnCols === columns) {
			btn.classList.add('active');
		} else {
			btn.classList.remove('active');
		}
	});

	// Persist user preference across sessions
	localStorage.setItem('brag-book-gallery-grid-columns', columns);
};

/**
 * Global state for demographic procedure filters
 * Stores arrays of selected filter values for each category
 */
window.bragBookProcedureFilters = {
	age: [],      // Age ranges like '18-24', '25-34', etc.
	gender: [],   // Gender values
	ethnicity: [], // Ethnicity values
	height: [],   // Height ranges
	weight: []    // Weight ranges
};

/**
 * Initialize demographic procedure filters
 * Called on page load and after AJAX content updates
 * Always regenerates filters based on current page content
 */
window.initializeProcedureFilters = function() {
	const details = document.getElementById('procedure-filters-details');
	if (details) {
		// Clean up any server-generated procedure badges first
		cleanupProcedureBadges();
		// Always regenerate filter options based on current page cards
		generateProcedureFilterOptions();
		// Mark as initialized but don't prevent regeneration
		details.dataset.initialized = 'true';
	}
};

/**
 * Force regenerate procedure filters (useful after AJAX content updates)
 * Clears the initialized flag and regenerates filters
 */
window.regenerateProcedureFilters = function() {
	const details = document.getElementById('procedure-filters-details');
	if (details) {
		// Clear the initialized flag to force regeneration
		details.dataset.initialized = 'false';
		// Clear any existing filter state
		window.bragBookProcedureFilters = {
			age: [],
			gender: [],
			ethnicity: [],
			height: [],
			weight: []
		};
		// Clean up any existing badges first
		cleanupActiveFiltersSection();
		// Regenerate filters
		initializeProcedureFilters();
	}
};

/**
 * Clean up the active filters section - remove all badges and hide section
 */
function cleanupActiveFiltersSection() {
	const activeFiltersSection = document.querySelector('.brag-book-gallery-active-filters');
	if (activeFiltersSection) {
		// Clear all badges
		const badgesContainers = activeFiltersSection.querySelectorAll('.brag-book-gallery-filter-badges');
		badgesContainers.forEach(container => {
			container.innerHTML = '';
		});

		// Hide the entire section
		activeFiltersSection.style.display = 'none';

		// Also remove any standalone badges
		const standaloneBadges = activeFiltersSection.querySelectorAll('.brag-book-gallery-filter-badge');
		standaloneBadges.forEach(badge => badge.remove());
	}
}

/**
 * Clean up any server-generated procedure badges
 * Removes badges that contain procedure names or data-filter-key attributes
 */
function cleanupProcedureBadges() {

	// Find all active filters sections
	const activeFiltersSections = document.querySelectorAll('.brag-book-gallery-active-filters');

	activeFiltersSections.forEach(section => {
		// Remove badges with procedure names (like "Non Surgical Skin Tightening")
		const procedureBadges = section.querySelectorAll('.brag-book-gallery-filter-badge');

		procedureBadges.forEach(badge => {
			// Check if it's a procedure badge by looking for data-filter-key or remove-filter onclick
			const hasFilterKey = badge.hasAttribute('data-filter-key');
			const hasRemoveFilter = badge.querySelector('button[onclick*="clearProcedureFilter"]');
			const hasSpanWithProcedureName = badge.querySelector('span') &&
				!badge.querySelector('[data-filter-type]'); // Not a demographic filter

			if (hasFilterKey || hasRemoveFilter || hasSpanWithProcedureName) {
				badge.remove();
			}
		});

		// Hide the section if it has no remaining content
		const remainingBadges = section.querySelectorAll('.brag-book-gallery-filter-badge');
		if (remainingBadges.length === 0) {
			section.style.display = 'none';
		}
	});

	// Also clean up any Clear All buttons that might be showing
	const clearAllButtons = document.querySelectorAll('.brag-book-gallery-clear-all-filters');
	clearAllButtons.forEach(button => {
		// Only hide if there are no demographic filters active
		const activeCheckboxes = document.querySelectorAll('.brag-book-gallery-filter-option input[type="checkbox"]:checked');
		if (activeCheckboxes.length === 0) {
			button.style.display = 'none';
		}
	});
}

/**
 * Generate filter options HTML based on available case data
 * Uses either complete dataset from config or falls back to DOM scanning
 */
window.generateProcedureFilterOptions = function() {
	// Helper function to escape HTML attribute values
	const escapeAttr = (text) => {
		if (!text) return '';
		return String(text)
			.replace(/&/g, '&amp;')
			.replace(/"/g, '&quot;')
			.replace(/'/g, '&#39;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;');
	};

	// Try multiple possible filter container IDs/classes
	const container = document.getElementById('brag-book-gallery-filters') ||
					  document.querySelector('.brag-book-gallery-filter-content') ||
					  document.querySelector('.brag-book-gallery-filters');
	if (!container) {
		return;
	}

	// Always generate filters based on visible case cards on the page
	const cards = document.querySelectorAll('.brag-book-gallery-case-card[data-card="true"]');
	const filterData = {
		age: new Set(),
		gender: new Set(),
		ethnicity: new Set(),
		height: new Set(),
		weight: new Set(),
		procedureDetails: new Map() // Map of detail name -> Set of values
	};

	// First pass: collect actual values to determine which ranges have data
	const ageValues = [];
	const heightValues = [];
	const weightValues = [];

	cards.forEach(card => {
		// Collect raw values
		const age = card.dataset.age;
		if (age) {
			ageValues.push(parseInt(age));
		}

		// Gender
		if (card.dataset.gender) {
			filterData.gender.add(card.dataset.gender);
		}

		// Ethnicity
		if (card.dataset.ethnicity) {
			filterData.ethnicity.add(card.dataset.ethnicity);
		}

		// Height
		const height = card.dataset.height;
		if (height) {
			const heightNum = parseInt(height);
			const unit = card.dataset.heightUnit || 'in';
			// Convert to inches for consistent comparison
			if (unit === 'cm') {
				heightValues.push(Math.round(heightNum / 2.54));
			} else {
				heightValues.push(heightNum);
			}
		}

		// Weight
		const weight = card.dataset.weight;
		if (weight) {
			const weightNum = parseInt(weight);
			const unit = card.dataset.weightUnit || 'lbs';
			// Convert to lbs for consistent comparison
			if (unit === 'kg') {
				weightValues.push(Math.round(weightNum * 2.205));
			} else {
				weightValues.push(weightNum);
			}
		}

		// Procedure Details - extract all data-procedure-detail-* attributes
		const datasetKeys = Object.keys(card.dataset);
		datasetKeys.forEach(key => {
			if (key.startsWith('procedureDetail')) {
				// Convert camelCase to readable label (e.g., procedureDetailImplantSize -> Implant Size)
				const labelKey = key.replace('procedureDetail', '');
				const label = labelKey.replace(/([A-Z])/g, ' $1').trim();

				const value = card.dataset[key];
				if (value) {
					// Handle comma-separated values (for array fields)
					const values = value.split(',').map(v => v.trim()).filter(v => v);
					values.forEach(v => {
						if (!filterData.procedureDetails.has(label)) {
							filterData.procedureDetails.set(label, new Set());
						}
						// Capitalize first letter of each word for display
						const displayValue = v.split(' ').map(word =>
							word.charAt(0).toUpperCase() + word.slice(1)
						).join(' ');
						filterData.procedureDetails.get(label).add(displayValue);
					});
				}
			}
		});
	});

	// Only add age ranges that have actual data
	if (ageValues.some(age => age >= 18 && age < 25)) filterData.age.add('18-24');
	if (ageValues.some(age => age >= 25 && age < 35)) filterData.age.add('25-34');
	if (ageValues.some(age => age >= 35 && age < 45)) filterData.age.add('35-44');
	if (ageValues.some(age => age >= 45 && age < 55)) filterData.age.add('45-54');
	if (ageValues.some(age => age >= 55 && age < 65)) filterData.age.add('55-64');
	if (ageValues.some(age => age >= 65)) filterData.age.add('65+');

	// Only add height ranges that have actual data (in inches)
	if (heightValues.some(h => h < 60)) filterData.height.add('Under 5\'0"');
	if (heightValues.some(h => h >= 60 && h < 64)) filterData.height.add('5\'0" - 5\'3"');
	if (heightValues.some(h => h >= 64 && h < 68)) filterData.height.add('5\'4" - 5\'7"');
	if (heightValues.some(h => h >= 68 && h < 72)) filterData.height.add('5\'8" - 5\'11"');
	if (heightValues.some(h => h >= 72)) filterData.height.add('6\'0" and above');

	// Only add weight ranges that have actual data (in lbs)
	if (weightValues.some(w => w < 120)) filterData.weight.add('Under 120 lbs');
	if (weightValues.some(w => w >= 120 && w < 150)) filterData.weight.add('120-149 lbs');
	if (weightValues.some(w => w >= 150 && w < 180)) filterData.weight.add('150-179 lbs');
	if (weightValues.some(w => w >= 180 && w < 210)) filterData.weight.add('180-209 lbs');
	if (weightValues.some(w => w >= 210)) filterData.weight.add('210+ lbs');

	// Generate the filter HTML
	generateFilterHTML(container, filterData);
};

/**
 * Generate the filter interface HTML from collected filter data
 * @param {HTMLElement} container - Container to insert filter HTML
 * @param {Object} filterData - Categorized filter options
 */
window.generateFilterHTML = function(container, filterData) {
	// Helper function to escape HTML attribute values
	const escapeAttr = (text) => {
		if (!text) return '';
		return String(text)
			.replace(/&/g, '&amp;')
			.replace(/"/g, '&quot;')
			.replace(/'/g, '&#39;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;');
	};

	// Slug-safe id segment for input/label pairing — strips quotes, punctuation,
	// whitespace so values like 5'4" - 5'7" don't break the id attribute.
	const toIdSlug = (text) => String(text)
		.toLowerCase()
		.replace(/[^a-z0-9]+/g, '-')
		.replace(/^-+|-+$/g, '');

	// Build filter HTML
	let html = '';

	// Age filter
	if (filterData.age.size > 0) {
		html += '<details class="brag-book-gallery-filter">';
		html += '<summary class="brag-book-gallery-filter-label">';
		html += '<span class="brag-book-gallery-filter-label__name">Age</span>';
		html += '<svg class="brag-book-gallery-filter-label__arrow" width="16" height="16" viewBox="0 0 12 12" fill="none" xmlns="http://www.w3.org/2000/svg">';
		html += '<path d="M3 4.5L6 7.5L9 4.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>';
		html += '</svg>';
		html += '</summary>';
		html += '<ul class="brag-book-gallery-filter-options">';
		Array.from(filterData.age).sort().forEach(value => {
			const id = `procedure-filter-age-${toIdSlug(value)}`;
			html += `<li class="brag-book-gallery-filter-option">
				<input type="checkbox" id="${id}" value="${escapeAttr(value)}" data-filter-type="age">
				<label for="${id}">${escapeAttr(value)}</label>
			</li>`;
		});
		html += '</ul>';
		html += '</details>';
	}

	// Gender filter
	if (filterData.gender.size > 0) {
		html += '<details class="brag-book-gallery-filter">';
		html += '<summary class="brag-book-gallery-filter-label">';
		html += '<span class="brag-book-gallery-filter-label__name">Gender</span>';
		html += '<svg class="brag-book-gallery-filter-label__arrow" width="16" height="16" viewBox="0 0 12 12" fill="none" xmlns="http://www.w3.org/2000/svg">';
		html += '<path d="M3 4.5L6 7.5L9 4.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>';
		html += '</svg>';
		html += '</summary>';
		html += '<ul class="brag-book-gallery-filter-options">';
		Array.from(filterData.gender).sort().forEach(value => {
			const id = `procedure-filter-gender-${toIdSlug(value)}`;
			const displayValue = value.charAt(0).toUpperCase() + value.slice(1);
			html += `<li class="brag-book-gallery-filter-option">
				<input type="checkbox" id="${id}" value="${escapeAttr(value)}" data-filter-type="gender">
				<label for="${id}">${escapeAttr(displayValue)}</label>
			</li>`;
		});
		html += '</ul>';
		html += '</details>';
	}

	// Ethnicity filter
	if (filterData.ethnicity.size > 0) {
		html += '<details class="brag-book-gallery-filter">';
		html += '<summary class="brag-book-gallery-filter-label">';
		html += '<span class="brag-book-gallery-filter-label__name">Ethnicity</span>';
		html += '<svg class="brag-book-gallery-filter-label__arrow" width="16" height="16" viewBox="0 0 12 12" fill="none" xmlns="http://www.w3.org/2000/svg">';
		html += '<path d="M3 4.5L6 7.5L9 4.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>';
		html += '</svg>';
		html += '</summary>';
		html += '<ul class="brag-book-gallery-filter-options">';
		Array.from(filterData.ethnicity).sort().forEach(value => {
			const id = `procedure-filter-ethnicity-${toIdSlug(value)}`;
			const displayValue = value.charAt(0).toUpperCase() + value.slice(1);
			html += `<li class="brag-book-gallery-filter-option">
				<input type="checkbox" id="${id}" value="${escapeAttr(value)}" data-filter-type="ethnicity">
				<label for="${id}">${escapeAttr(displayValue)}</label>
			</li>`;
		});
		html += '</ul>';
		html += '</details>';
	}

	// Height filter
	if (filterData.height.size > 0) {
		html += '<details class="brag-book-gallery-filter">';
		html += '<summary class="brag-book-gallery-filter-label">';
		html += '<span class="brag-book-gallery-filter-label__name">Height</span>';
		html += '<svg class="brag-book-gallery-filter-label__arrow" width="16" height="16" viewBox="0 0 12 12" fill="none" xmlns="http://www.w3.org/2000/svg">';
		html += '<path d="M3 4.5L6 7.5L9 4.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>';
		html += '</svg>';
		html += '</summary>';
		html += '<ul class="brag-book-gallery-filter-options">';
		Array.from(filterData.height).sort().forEach(value => {
			const id = `procedure-filter-height-${toIdSlug(value)}`;
			html += `<li class="brag-book-gallery-filter-option">
				<input type="checkbox" id="${id}" value="${escapeAttr(value)}" data-filter-type="height">
				<label for="${id}">${escapeAttr(value)}</label>
			</li>`;
		});
		html += '</ul>';
		html += '</details>';
	}

	// Weight filter
	if (filterData.weight.size > 0) {
		html += '<details class="brag-book-gallery-filter">';
		html += '<summary class="brag-book-gallery-filter-label">';
		html += '<span class="brag-book-gallery-filter-label__name">Weight</span>';
		html += '<svg class="brag-book-gallery-filter-label__arrow" width="16" height="16" viewBox="0 0 12 12" fill="none" xmlns="http://www.w3.org/2000/svg">';
		html += '<path d="M3 4.5L6 7.5L9 4.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>';
		html += '</svg>';
		html += '</summary>';
		html += '<ul class="brag-book-gallery-filter-options">';
		Array.from(filterData.weight).sort().forEach(value => {
			const id = `procedure-filter-weight-${toIdSlug(value)}`;
			html += `<li class="brag-book-gallery-filter-option">
				<input type="checkbox" id="${id}" value="${escapeAttr(value)}" data-filter-type="weight">
				<label for="${id}">${escapeAttr(value)}</label>
			</li>`;
		});
		html += '</ul>';
		html += '</details>';
	}

	// Procedure Details filters
	if (filterData.procedureDetails && filterData.procedureDetails.size > 0) {
		filterData.procedureDetails.forEach((values, label) => {
			if (values.size > 0) {
				// Convert label to attribute name for filter type
				const filterType = 'procedure_detail_' + label.toLowerCase().replace(/\s+/g, '_');

				html += '<details class="brag-book-gallery-filter">';
				html += '<summary class="brag-book-gallery-filter-label">';
				html += `<span class="brag-book-gallery-filter-label__name">${escapeAttr(label)}</span>`;
				html += '<svg class="brag-book-gallery-filter-label__arrow" width="16" height="16" viewBox="0 0 12 12" fill="none" xmlns="http://www.w3.org/2000/svg">';
				html += '<path d="M3 4.5L6 7.5L9 4.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>';
				html += '</svg>';
				html += '</summary>';
				html += '<ul class="brag-book-gallery-filter-options">';

				Array.from(values).sort().forEach(value => {
					const id = `procedure-filter-${toIdSlug(filterType)}-${toIdSlug(value)}`;
					const lowerValue = value.toLowerCase();
					html += `<li class="brag-book-gallery-filter-option">
						<input type="checkbox" id="${id}" value="${escapeAttr(lowerValue)}" data-filter-type="${escapeAttr(filterType)}">
						<label for="${id}">${escapeAttr(value)}</label>
					</li>`;
				});

				html += '</ul>';
				html += '</details>';
			}
		});
	}

	container.innerHTML = html || '<p>No filters available</p>';

	// Add event listeners to all checkboxes
	const filterCheckboxes = container.querySelectorAll('input[type="checkbox"]');
	filterCheckboxes.forEach(checkbox => {
		checkbox.addEventListener('change', function() {
			try {
				if (typeof window.applyProcedureFilters === 'function') {
					window.applyProcedureFilters();
				} else {
					console.error('window.applyProcedureFilters function not found, typeof:', typeof window.applyProcedureFilters);
				}
			} catch (error) {
				console.error('Error calling applyProcedureFilters:', error);
			}
		});
	});

	// Show/hide the details element based on whether filters exist
	const details = document.getElementById('procedure-filters-details');
	if (details) {
		const hasFilters = html && html !== '<p>No filters available</p>';
		if (hasFilters) {
			details.style.display = '';
		} else {
			details.style.display = 'none';
		}
	}
};

/**
 * Apply active demographic filters to case cards
 * Handles both complete dataset filtering and DOM-based filtering
 */
window.applyProcedureFilters = function() {
	const checkboxes = document.querySelectorAll('.brag-book-gallery-filter-option input:checked');

	// Reset filter state
	window.bragBookProcedureFilters = {
		age: [],
		gender: [],
		ethnicity: [],
		height: [],
		weight: [],
		procedureDetails: {} // Store procedure detail filters as object
	};

	// Collect selected filters
	checkboxes.forEach(checkbox => {
		const filterType = checkbox.dataset.filterType;
		const value = checkbox.value;

		// Check if this is a procedure detail filter
		if (filterType.startsWith('procedure_detail_')) {
			// Extract the detail name (e.g., 'implant_size' from 'procedure_detail_implant_size')
			const detailName = filterType.replace('procedure_detail_', '');
			if (!window.bragBookProcedureFilters.procedureDetails[detailName]) {
				window.bragBookProcedureFilters.procedureDetails[detailName] = [];
			}
			window.bragBookProcedureFilters.procedureDetails[detailName].push(value);
		} else if (window.bragBookProcedureFilters[filterType]) {
			window.bragBookProcedureFilters[filterType].push(value);
		}
	});

	// Check if any filters are selected
	const hasActiveFilters = Object.keys(window.bragBookProcedureFilters).some(key => {
		if (key === 'procedureDetails') {
			return Object.keys(window.bragBookProcedureFilters.procedureDetails).length > 0;
		}
		return window.bragBookProcedureFilters[key].length > 0;
	});

	// Update filter badges
	updateFilterBadges();

	// Always filter only the visible cards on the current page
	let cards = document.querySelectorAll('.brag-book-gallery-case-card[data-card="true"]');

	// Fallback selectors if the primary selector doesn't find cards
	if (cards.length === 0) {
		cards = document.querySelectorAll('.brag-book-gallery-case-grid .brag-book-gallery-case-card');
	}
	if (cards.length === 0) {
		cards = document.querySelectorAll('.brag-book-gallery-case-card');
	}

	// Debug: log the first card's data attributes
	if (cards.length > 0) {
		const firstCard = cards[0];
	}

	if (!hasActiveFilters) {
		// No filters selected, show all currently loaded cards
		cards.forEach(card => {
			card.style.display = '';
		});

		// Filter results element no longer used - removed

		// Show Load More button if it exists since no filters are active
		const loadMoreBtn = document.querySelector('button[onclick*="loadMoreCases"]') ||
						   document.querySelector('.brag-book-gallery-load-more button');
		const loadMoreContainer = loadMoreBtn ? (loadMoreBtn.closest('.brag-book-gallery-load-more-container') || loadMoreBtn.parentElement) : null;
		if (loadMoreContainer && loadMoreBtn.hasAttribute('data-start-page')) {
			loadMoreContainer.style.display = '';
		}

		return;
	}

	// Filter the visible cards based on their data attributes
	let visibleCount = 0;
	cards.forEach((card, index) => {
		let show = true;
		const caseId = card.dataset.caseId;

		// Check age filter
		if (window.bragBookProcedureFilters.age.length > 0) {
			const cardAge = parseInt(card.dataset.age);
			let ageMatch = false;
			window.bragBookProcedureFilters.age.forEach(range => {
				if (range === '18-24' && cardAge >= 18 && cardAge < 25) {
					ageMatch = true;
				}
				else if (range === '25-34' && cardAge >= 25 && cardAge < 35) {
					ageMatch = true;
				}
				else if (range === '35-44' && cardAge >= 35 && cardAge < 45) {
					ageMatch = true;
				}
				else if (range === '45-54' && cardAge >= 45 && cardAge < 55) {
					ageMatch = true;
				}
				else if (range === '55-64' && cardAge >= 55 && cardAge < 65) {
					ageMatch = true;
				}
				else if (range === '65+' && cardAge >= 65) {
					ageMatch = true;
				}
			});

			if (!ageMatch) {
				show = false;
			}
		}

		// Check gender filter
		if (show && window.bragBookProcedureFilters.gender.length > 0) {
			const cardGender = (card.dataset.gender || '').toLowerCase();
			const filterGenders = window.bragBookProcedureFilters.gender.map(g => g.toLowerCase());

			if (!filterGenders.includes(cardGender)) {
				show = false;
			}
		}

		// Check ethnicity filter
		if (show && window.bragBookProcedureFilters.ethnicity.length > 0) {
			const cardEthnicity = (card.dataset.ethnicity || '').toLowerCase();
			const filterEthnicities = window.bragBookProcedureFilters.ethnicity.map(e => e.toLowerCase());

			if (!filterEthnicities.includes(cardEthnicity)) {
				show = false;
			}
		}

		// Check height filter
		if (show && window.bragBookProcedureFilters.height.length > 0) {
			const cardHeight = parseInt(card.dataset.height);
			let heightMatch = false;

			window.bragBookProcedureFilters.height.forEach(range => {
				if (range === 'Under 5\'0"' && cardHeight < 60) {
					heightMatch = true;
				}
				else if (range === '5\'0" - 5\'3"' && cardHeight >= 60 && cardHeight < 64) {
					heightMatch = true;
				}
				else if (range === '5\'4" - 5\'7"' && cardHeight >= 64 && cardHeight < 68) {
					heightMatch = true;
				}
				else if (range === '5\'8" - 5\'11"' && cardHeight >= 68 && cardHeight < 72) {
					heightMatch = true;
				}
				else if (range === '6\'0" and above' && cardHeight >= 72) {
					heightMatch = true;
				}
			});

			if (!heightMatch) show = false;
		}

		// Check weight filter
		if (show && window.bragBookProcedureFilters.weight.length > 0) {
			const cardWeight = parseInt(card.dataset.weight);
			let weightMatch = false;

			window.bragBookProcedureFilters.weight.forEach(range => {
				// Assume weight is in lbs (matching the ranges we generate)
				if (range === 'Under 120 lbs' && cardWeight < 120) weightMatch = true;
				else if (range === '120-149 lbs' && cardWeight >= 120 && cardWeight < 150) weightMatch = true;
				else if (range === '150-179 lbs' && cardWeight >= 150 && cardWeight < 180) weightMatch = true;
				else if (range === '180-209 lbs' && cardWeight >= 180 && cardWeight < 210) weightMatch = true;
				else if (range === '210+ lbs' && cardWeight >= 210) weightMatch = true;
			});

			if (!weightMatch) show = false;
		}

		// Check procedure detail filters
		if (show && Object.keys(window.bragBookProcedureFilters.procedureDetails).length > 0) {
			// Check each procedure detail filter type
			for (const detailName in window.bragBookProcedureFilters.procedureDetails) {
				const filterValues = window.bragBookProcedureFilters.procedureDetails[detailName];
				if (filterValues.length > 0) {
					// Get the card's value for this procedure detail
					const dataAttrName = 'procedureDetail' + detailName.split('_').map(word =>
						word.charAt(0).toUpperCase() + word.slice(1)
					).join('');
					const cardValue = (card.dataset[dataAttrName] || '').toLowerCase();

					// Check if the card's value matches any of the selected filter values
					let detailMatch = false;
					if (cardValue) {
						// Handle comma-separated values (for array fields)
						const cardValues = cardValue.split(',').map(v => v.trim());
						filterValues.forEach(filterValue => {
							if (cardValues.includes(filterValue.toLowerCase())) {
								detailMatch = true;
							}
						});
					}

					if (!detailMatch) {
						show = false;
						break; // No need to check other details if this one doesn't match
					}
				}
			}
		}

		// Show/hide card
		card.style.display = show ? '' : 'none';
		if (show) visibleCount++;
	});

	// Filter results element no longer used - removed

	// Close the details after applying filters and update visual indicator
	const details = document.getElementById('procedure-filters-details');
	if (details) {
		details.open = false;
		// Add/remove visual indicator based on whether filters are active
		const toggle = details.querySelector('.brag-book-gallery-filter-dropdown__toggle');
		if (toggle) {
			if (hasActiveFilters) {
				toggle.classList.add('has-active-filters');
			} else {
				toggle.classList.remove('has-active-filters');
			}
		}
	}

	// Hide Load More button when filters are active, show when no filters
	const loadMoreBtn = document.querySelector('button[onclick*="loadMoreCases"]') ||
					   document.querySelector('.brag-book-gallery-load-more button');
	const loadMoreContainer = loadMoreBtn ? (loadMoreBtn.closest('.brag-book-gallery-load-more-container') || loadMoreBtn.parentElement) : null;
	if (loadMoreContainer) {
		loadMoreContainer.style.display = hasActiveFilters ? 'none' : '';
	}
};

/**
 * Clear all active demographic filters and show all cases
 */
window.clearProcedureFilters = function() {

	// 1. Uncheck all filter checkboxes
	const checkboxes = document.querySelectorAll('.brag-book-gallery-filter-option input[type="checkbox"]');
	checkboxes.forEach(checkbox => {
		checkbox.checked = false;
	});

	// 2. Reset global filter state to empty arrays
	if (window.bragBookProcedureFilters) {
		window.bragBookProcedureFilters.age = [];
		window.bragBookProcedureFilters.gender = [];
		window.bragBookProcedureFilters.ethnicity = [];
		window.bragBookProcedureFilters.height = [];
		window.bragBookProcedureFilters.weight = [];
		window.bragBookProcedureFilters.procedureDetails = {};
	}

	// 3. Show all case cards
	const cards = document.querySelectorAll('.brag-book-gallery-case-card');
	cards.forEach(card => {
		card.style.display = '';
		card.style.visibility = '';
	});

	// 4. Remove has-active-filters class from wrapper
	const galleryWrapper = document.querySelector('.brag-book-gallery-wrapper');
	if (galleryWrapper && galleryWrapper.classList.contains('has-active-filters')) {
		galleryWrapper.classList.remove('has-active-filters');
	}

	// 5. Hide the active filters section and clear badges
	const activeFiltersSection = document.querySelector('.brag-book-gallery-active-filters');
	if (activeFiltersSection) {
		activeFiltersSection.style.display = 'none';
		activeFiltersSection.innerHTML = '';
	}

	// Filter results element no longer used - removed

	// 7. Show Load More button if it exists
	const loadMoreBtn = document.querySelector('button[onclick*="loadMoreCases"]') ||
					   document.querySelector('.brag-book-gallery-load-more button');
	if (loadMoreBtn) {
		const loadMoreContainer = loadMoreBtn.closest('.brag-book-gallery-load-more-container') || loadMoreBtn.parentElement;
		if (loadMoreContainer) {
			loadMoreContainer.style.display = '';
		}
	}

	// 8. Hide the Clear All button
	const clearAllButton = document.querySelector('.brag-book-gallery-clear-all-filters');
	if (clearAllButton) {
		clearAllButton.style.display = 'none';
	}

	// 9. Remove has-active-filters class from filter dropdown toggle
	const filterDropdown = document.getElementById('procedure-filters-details');
	if (filterDropdown) {
		filterDropdown.open = false;
		const summary = filterDropdown.querySelector('summary');
		if (summary && summary.classList.contains('has-active-filters')) {
			summary.classList.remove('has-active-filters');
		}
	}

};

/**
 * Synchronize image heights within a case card for consistent display
 * @param {HTMLImageElement} img - The image element that just loaded
 */
window.syncImageHeights = function(img) {
	// Hide skeleton loader and show image
	img.style.opacity = '1';
	// Find the skeleton loader in the image container (new structure with anchor wrapping picture)
	const container = img.closest('.brag-book-gallery-image-container');
	if (container) {
		const loader = container.querySelector('.brag-book-gallery-skeleton-loader');
		if (loader) loader.style.display = 'none';
	}

	// Get the parent case images container
	const caseContainer = img.closest('.brag-book-gallery-case-images');
	if (!caseContainer) return;

	// Get both images in this case
	const images = caseContainer.querySelectorAll('img');

	// Check if both images are loaded
	let allLoaded = true;
	images.forEach(image => {
		if (!image.complete || !image.naturalHeight) {
			allLoaded = false;
		}
	});

	if (!allLoaded) return; // Wait for both images to load

	// Find the maximum aspect ratio (height/width)
	let maxAspectRatio = 0;
	images.forEach(image => {
		const aspectRatio = image.naturalHeight / image.naturalWidth;
		if (aspectRatio > maxAspectRatio) {
			maxAspectRatio = aspectRatio;
		}
	});

	// Set the padding-bottom based on the tallest image's aspect ratio
	const imageContainers = caseContainer.querySelectorAll('.brag-book-gallery-image-container');
	imageContainers.forEach(container => {
		container.style.paddingBottom = (maxAspectRatio * 100) + '%';
	});
};

/**
 * Load case details into gallery content (backward compatibility wrapper)
 * @param {string} caseId - The case ID to load
 * @param {string} procedureId - The procedure ID
 * @param {string} procedureSlug - The procedure URL slug
 * @param {string} procedureIds - Comma-separated procedure IDs
 */
window.loadCaseDetails = function(caseId, procedureId, procedureSlug, procedureIds) {
	// For backwards compatibility, call the new function without procedure name
	window.loadCaseDetailsWithName(caseId, procedureId, procedureSlug, '', procedureIds);
};

/**
 * Load case details with full context including procedure name
 * @param {string} caseId - The case ID to load
 * @param {string} procedureId - The procedure ID
 * @param {string} procedureSlug - The procedure URL slug
 * @param {string} procedureName - Display name for the procedure
 * @param {string} procedureIds - Comma-separated procedure IDs
 */
window.loadCaseDetailsWithName = function(caseId, procedureId, procedureSlug, procedureName, procedureIds) {
	const galleryContent = document.getElementById('gallery-content');
	if (!galleryContent) {
		console.error('Gallery content container not found');
		return;
	}

	// If procedureIds not provided, try to get from the case card
	if (!procedureIds) {
		const caseCard = document.querySelector(`.brag-book-gallery-case-card[data-case-id="${caseId}"]`);
		if (caseCard && caseCard.dataset.procedureIds) {
			procedureIds = caseCard.dataset.procedureIds;
		}
	}

	// Show loading state
	galleryContent.innerHTML = '<div class="brag-book-gallery-loading">Loading case details...</div>';

	// Update URL to reflect the case being viewed
	if (procedureSlug && window.history && window.history.pushState) {
		// Get the base gallery URL
		const galleryWrapper = document.querySelector('.brag-book-gallery-wrapper');
		let basePath = galleryWrapper?.dataset.baseUrl || window.location.pathname;

		// Clean up the base path - remove any existing procedure/case segments
		basePath = basePath.replace(/\/[^\/]+\/\d+\/?$/, ''); // Remove /procedure/123
		basePath = basePath.replace(/\/[^\/]+\/?$/, ''); // Remove /procedure if present
		basePath = basePath.replace(/\/$/, ''); // Remove trailing slash

		// If we still don't have a proper base, use the first segment
		if (!basePath || basePath === '') {
			const pathSegments = window.location.pathname.split('/').filter(s => s);
			basePath = pathSegments.length > 0 ? '/' + pathSegments[0] : '';
		}

		// Build the new URL: /gallery-page/procedure-slug/case-id
		const newUrl = `${basePath}/${procedureSlug}/${caseId}`;

		// Update browser URL without page reload
		window.history.pushState(
			{ caseId: caseId, procedureId: procedureId, procedureSlug: procedureSlug },
			'',
			newUrl
		);
	}

	// Prepare request parameters
	const requestParams = {
		action: 'brag_book_gallery_load_case_details',
		case_id: caseId,
		nonce: bragBookGalleryConfig.nonce
	};

	// Add procedure ID if provided
	if (procedureId) {
		requestParams.procedure_id = procedureId;
	}

	// Add procedure slug if provided (for display context)
	if (procedureSlug) {
		requestParams.procedure_slug = procedureSlug;
	}

	// Add procedure name if provided (for display)
	if (procedureName) {
		requestParams.procedure_name = procedureName;
	}

	// Add procedure IDs if provided (for API request)
	if (procedureIds) {
		requestParams.procedure_ids = procedureIds;
	}

	// Make AJAX request to load case details
	fetch(bragBookGalleryConfig.ajaxUrl, {
		method: 'POST',
		headers: {
			'Content-Type': 'application/x-www-form-urlencoded',
		},
		body: new URLSearchParams(requestParams)
	})
		.then(response => response.json())
		.then(data => {
			if (data.success) {
				galleryContent.innerHTML = data.data.html;

				// Scroll to top of gallery content area smoothly after content loads
				const wrapper = document.querySelector('.brag-book-gallery-wrapper');
				if (wrapper) {
					wrapper.scrollIntoView({ behavior: scrollBehavior(), block: 'start' });
				} else {
					// Fallback to scrolling to gallery content
					galleryContent.scrollIntoView({ behavior: scrollBehavior(), block: 'start' });
				}
			} else {
				let errorMessage = 'Unknown error';
				if (data.data) {
					if (typeof data.data === 'string') {
						errorMessage = data.data;
					} else if (data.data.message) {
						errorMessage = data.data.message;
					} else {
						errorMessage = JSON.stringify(data.data);
					}
				}
				galleryContent.innerHTML = '<div class="brag-book-gallery-error">Failed to load case details: ' + errorMessage + '</div>';
			}
		})
		.catch(error => {
			console.error('Error loading case details:', error);
			galleryContent.innerHTML = '<div class="brag-book-gallery-error">Error loading case details. Please try again.</div>';
		});
};

/**
 * Load more cases via direct API (optimized) with AJAX fallback
 * @param {HTMLElement} button - The Load More button element
 */
window.loadMoreCases = function(button) {
	// Disable button and show loading state
	button.disabled = true;
	const originalText = button.textContent;
	button.textContent = 'Loading...';

	// Get data from button attributes
	const startPage = button.getAttribute('data-start-page');
	const procedureIds = button.getAttribute('data-procedure-ids');
	const procedureName = button.getAttribute('data-procedure-name') || '';

	// Check if there's an active procedure filter with nudity
	let hasNudity = false;
	const activeFilterLink = document.querySelector('.brag-book-gallery-nav-link.brag-book-gallery-active');
	if (activeFilterLink && activeFilterLink.dataset.nudity === 'true') {
		hasNudity = true;
	}

	// Get all currently loaded case IDs to prevent duplicates
	const loadedCases = document.querySelectorAll('[data-case-id]');
	const loadedIds = Array.from(loadedCases).map(el => el.getAttribute('data-case-id')).filter(Boolean);

	loadMoreCasesViaAjax(button, startPage, procedureIds, procedureName, hasNudity, loadedIds, originalText);
};

/**
 * Load the next page of cases from the server, which returns rendered card HTML
 */
function loadMoreCasesViaAjax(button, startPage, procedureIds, procedureName, hasNudity, loadedIds, originalText) {
	// Get AJAX configuration
	const nonce = window.bragBookGalleryConfig?.nonce || '';
	const ajaxUrl = window.bragBookGalleryConfig?.ajaxUrl || '/wp-admin/admin-ajax.php';

	// Get current procedure context from active nav link
	const activeLink = document.querySelector('.brag-book-gallery-nav-link.brag-book-gallery-active');
	const currentProcedureId = activeLink?.dataset.procedureId || '';
	const currentTermId = activeLink?.dataset.termId || '';

	// Prepare AJAX data
	const formData = new FormData();
	formData.append('action', 'brag_book_gallery_load_more_cases');
	formData.append('nonce', nonce);
	formData.append('start_page', startPage);
	formData.append('procedure_ids', procedureIds);
	formData.append('procedure_name', procedureName);
	formData.append('has_nudity', hasNudity ? '1' : '0');
	formData.append('loaded_ids', loadedIds.join(','));
	formData.append('current_procedure_id', currentProcedureId);
	formData.append('current_term_id', currentTermId);

	// Make AJAX request
	fetchWithFreshNonce(ajaxUrl, {
		method: 'POST',
		body: formData
	})
		.then(response => response.json())
		.then(data => {
			if (data.success) {
				processLoadMoreResult(data, button, originalText, startPage);
			} else {
				console.error('Failed to load more cases:', data.data ? data.data.message : 'Unknown error');
				button.disabled = false;
				button.textContent = originalText;
				alert('Failed to load more cases. Please try again.');
			}
		})
		.catch(error => {
			console.error('AJAX fallback error loading more cases:', error);
			button.disabled = false;
			button.textContent = originalText;
			alert('Error loading more cases. Please check your connection and try again.');
		});
}

/**
 * Process the result from either direct API or AJAX for load more cases
 */
function processLoadMoreResult(result, button, originalText, startPage) {
	const data = result.data || result; // Handle both AJAX response format and direct API format

	// Find the cases grid container (try multiple possible selectors)
	let container = document.querySelector('.brag-book-gallery-case-grid.masonry-layout'); // PHP standard (new)
	if (!container) {
		container = document.querySelector('.brag-book-gallery-cases-grid'); // Previous JS version
	}
	if (!container) {
		container = document.querySelector('.brag-book-gallery-case-grid'); // Legacy JS
	}
	if (!container) {
		container = document.querySelector('.brag-book-gallery-cases-container'); // Outer container
	}
	if (!container) {
		// Try nested structures
		container = document.querySelector('.brag-book-gallery-cases-container .brag-book-gallery-cases-grid');
	}
	if (!container) {
		container = document.querySelector('.brag-book-gallery-grid'); // Fallback
	}

	if (container) {
		if (data.html) {
			// Find the last case card in the grid
			const lastCard = container.querySelector('.brag-book-gallery-case-card:last-child');
			if (lastCard) {
				// Insert after the last card
				lastCard.insertAdjacentHTML('afterend', data.html);
			} else {
				// If no cards exist, add to the container
				container.insertAdjacentHTML('beforeend', data.html);
			}
		} else {
			console.error('No HTML received from server');
		}
	} else {
		console.error('Container not found - tried .brag-book-gallery-case-grid.masonry-layout, .brag-book-gallery-cases-grid, .brag-book-gallery-case-grid, .brag-book-gallery-cases-container, and .brag-book-gallery-grid');
	}

	// Update button for next load
	const newCasesLoaded = data.casesLoaded || 0;

	if (data.hasMore && newCasesLoaded > 0) {
		// Increment page by 1 since we load 1 page at a time
		button.setAttribute('data-start-page', parseInt(startPage) + 1);
		button.disabled = false;
		button.textContent = originalText;
	} else {
		const loadMoreContainer = button.closest('.brag-book-gallery-load-more-container') || button.parentElement;
		if (loadMoreContainer) {
			loadMoreContainer.style.display = 'none';
		}
	}

	// Update the count display - only if we found the container
	if (container) {
		// Try multiple possible selectors for the count label
		const countLabel = document.querySelector('.brag-book-gallery-favorite-count-label') ||
		                   document.querySelector('.cases-count') ||
		                   document.querySelector('[class*="count-label"]');
		if (countLabel) {
			// Count only the gallery case cards, not all elements with data-case-id
			const currentShown = container.querySelectorAll('.brag-book-gallery-case-card').length;
			const match = countLabel.textContent.match(/(\d+) of (\d+)/);
			if (match) {
				const total = match[2];
				countLabel.textContent = 'Showing ' + currentShown + ' of ' + total;
			}
		}
	}

	// Regenerate filters since new cases were loaded
	if (newCasesLoaded > 0) {
		setTimeout(() => {
			regenerateProcedureFilters();
		}, 100);
	}

	// Note: Nudity warnings are now handled at render time based on data-nudity attribute
}

/**
 * Clear procedure filter and reload gallery
 */
window.clearProcedureFilter = function() {
	// Reload the gallery to show all cases
	window.location.href = window.location.origin + window.location.pathname.split('/').slice(0, -1).join('/') + '/';
};


// Filter results element no longer used - function removed

/**
 * Update filter badges based on active demographic filters only
 */
function updateFilterBadges() {
	// Remove any old/legacy filter badges container
	const oldBadgesContainer = document.querySelector('.brag-book-gallery-filter-badges');
	if (oldBadgesContainer) {
		oldBadgesContainer.remove();
	}

	// Find or create the active filters section
	const controlsLeft = document.querySelector('.brag-book-gallery-controls-left');
	const clearAllButton = controlsLeft ? controlsLeft.querySelector('.brag-book-gallery-clear-all-filters') : null;

	// Look for active filters section specifically within the controls left area
	let activeFiltersSection = controlsLeft ? controlsLeft.querySelector('.brag-book-gallery-active-filters') : null;

	if (!activeFiltersSection) {
		// Create it if it doesn't exist
		activeFiltersSection = document.createElement('div');
		activeFiltersSection.className = 'brag-book-gallery-active-filters';

		// Insert before the Clear All button inside controls-left
		if (clearAllButton && controlsLeft) {
			controlsLeft.insertBefore(activeFiltersSection, clearAllButton);
		} else if (controlsLeft) {
			// Fallback: append to controls left if no clear button found
			controlsLeft.appendChild(activeFiltersSection);
		}
	}

	// Always clear all existing badges first
	activeFiltersSection.innerHTML = '';

	// Get checked demographic filter checkboxes directly from the DOM
	const checkedFilters = document.querySelectorAll('.brag-book-gallery-filter-option input[type="checkbox"]:checked');

	if (checkedFilters.length === 0) {
		// Hide the active filters section when no filters are applied
		activeFiltersSection.style.display = 'none';

		// Remove the Clear All button if it exists
		const existingClearAllButton = document.querySelector('.brag-book-gallery-clear-all-filters');
		if (existingClearAllButton) {
			existingClearAllButton.remove();
		}

		return;
	}

	// Show the active filters section when filters are applied
	activeFiltersSection.style.display = 'flex';

	// Create badges for each checked demographic filter
	checkedFilters.forEach(checkbox => {
		const filterType = checkbox.dataset.filterType;
		const filterValue = checkbox.value;
		const label = checkbox.parentNode.querySelector('label');
		const displayValue = label ? label.textContent.trim() : filterValue;

		const badge = document.createElement('div');
		badge.className = 'brag-book-gallery-filter-badge';
		badge.setAttribute('data-filter-key', `${filterType}:${filterValue}`);
		badge.setAttribute('data-filter-type', filterType);
		badge.setAttribute('data-filter-value', filterValue);

		// Format the display type
		let displayType;
		if (filterType.startsWith('procedure_detail_')) {
			// For procedure details, extract and format the label
			// e.g., 'procedure_detail_implant_size' -> 'Implant Size'
			const detailName = filterType.replace('procedure_detail_', '');
			displayType = detailName.split('_').map(word =>
				word.charAt(0).toUpperCase() + word.slice(1)
			).join(' ');
		} else {
			// Capitalize standard filter type
			displayType = filterType.charAt(0).toUpperCase() + filterType.slice(1);
		}

		badge.innerHTML = `
			<span class="brag-book-gallery-badge-text">${escapeHtml(displayType)}: ${escapeHtml(displayValue)}</span>
			<button class="brag-book-gallery-badge-remove" aria-label="Remove ${escapeHtml(displayType)}: ${escapeHtml(displayValue)} filter">
				<svg width="14" height="14" viewBox="0 0 14 14" fill="currentColor">
					<path d="M13 1L1 13M1 1l12 12" stroke="currentColor" stroke-width="2" stroke-linecap="round"></path>
				</svg>
			</button>
		`;

		activeFiltersSection.appendChild(badge);
	});

	// Add Clear All button after the active filters section if there are any filters
	if (checkedFilters.length > 0) {
		// Remove any existing Clear All button first
		const existingClearAllButton = document.querySelector('.brag-book-gallery-clear-all-filters');
		if (existingClearAllButton) {
			existingClearAllButton.remove();
		}

		const clearAllButton = document.createElement('button');
		clearAllButton.className = 'brag-book-gallery-clear-all-filters';
		clearAllButton.setAttribute('data-action', 'clear-filters');
		clearAllButton.textContent = 'Clear All';
		clearAllButton.onclick = function(event) {
			event.preventDefault();

			// Try multiple approaches to call the function
			try {
				// Method 1: Direct call
				if (typeof window.clearProcedureFilters === 'function') {
					window.clearProcedureFilters();
					return;
				}

				// Method 2: Try global scope
				if (typeof clearProcedureFilters === 'function') {
					clearProcedureFilters();
					return;
				}

				// Uncheck all filter checkboxes
				const checkboxes = document.querySelectorAll('.brag-book-gallery-filter-option input[type="checkbox"]');
				checkboxes.forEach(checkbox => {
					checkbox.checked = false;
				});

				// Show all cards
				const cards = document.querySelectorAll('.brag-book-gallery-case-card');
				cards.forEach(card => {
					card.style.display = '';
				});

				// Hide active filters section
				const activeFiltersSection = document.querySelector('.brag-book-gallery-active-filters');
				if (activeFiltersSection) {
					activeFiltersSection.style.display = 'none';
					activeFiltersSection.innerHTML = '';
				}

				// Filter results element no longer used - removed

				// Remove has-active-filters class
				const toggle = document.querySelector('.brag-book-gallery-filter-dropdown__toggle');
				if (toggle) {
					toggle.classList.remove('has-active-filters');
				}

			} catch (error) {
				console.error('Error in Clear All button:', error);
			}
		};

		// Insert the Clear All button after the active filters section
		if (activeFiltersSection.parentNode) {
			activeFiltersSection.parentNode.insertBefore(clearAllButton, activeFiltersSection.nextSibling);
		}
	} else {
		// Remove Clear All button if no filters are active
		const existingClearAllButton = document.querySelector('.brag-book-gallery-clear-all-filters');
		if (existingClearAllButton) {
			existingClearAllButton.remove();
		}
	}
}

/**
 * Remove a specific filter badge and update the filtering
 * @param {string} filterType - The type of filter (age, gender, etc.)
 * @param {string} filterValue - The value of the filter to remove
 */
window.removeFilterBadge = function(filterType, filterValue) {
	// Find and uncheck the corresponding checkbox
	// We can't use querySelector with value attribute containing quotes, so iterate through checkboxes
	const checkboxes = document.querySelectorAll(`#brag-book-gallery-filters input[data-filter-type="${filterType}"]`);
	let foundCheckbox = null;

	checkboxes.forEach(cb => {
		if (cb.value === filterValue) {
			foundCheckbox = cb;
		}
	});

	if (foundCheckbox) {
		foundCheckbox.checked = false;
	}

	// Re-apply filters to update the display
	applyProcedureFilters();
};



/**
 * Calculate and apply image aspect ratio dynamically
 * @param {HTMLImageElement} img - The image element that has loaded
 */
window.bragBookSetImageAspectRatio = function(img) {
	// Get the natural dimensions of the image
	const naturalWidth = img.naturalWidth;
	const naturalHeight = img.naturalHeight;

	// Only proceed if we have valid dimensions
	if (naturalWidth && naturalHeight) {
		// Calculate aspect ratio as width/height
		const aspectRatio = naturalWidth + '/' + naturalHeight;

		// Find the parent container (either .brag-book-gallery-image-container or .brag-book-gallery-thumb-image)
		const container = img.closest('.brag-book-gallery-image-container, .brag-book-gallery-thumb-image');

		if (container) {
			// Apply the aspect ratio using CSS aspect-ratio property
			container.style.aspectRatio = aspectRatio;
			container.style.width = '100%';
			container.style.height = 'auto';
			container.style.minHeight = 'auto';
			container.style.maxHeight = 'none';

			// Ensure the image fills the container properly
			img.style.width = '100%';
			img.style.height = '100%';
			img.style.objectFit = 'contain';

			// Remove the loading indicator
			container.removeAttribute('data-image-loading');
		}
	}
};

/**
 * Initialize infinite scroll functionality for automatic content loading
 * Triggers load more when user scrolls near bottom of page
 */
window.initInfiniteScroll = function() {
	// Check if infinite scroll is enabled
	const infiniteScrollEnabled = window.bragBookGalleryConfig?.infiniteScroll === 'yes';
	if (!infiniteScrollEnabled) {
		return;
	}

	let isLoading = false;
	let scrollTimeout;

	const handleScroll = () => {
		// Clear previous timeout
		clearTimeout(scrollTimeout);

		// Debounce scroll events
		scrollTimeout = setTimeout(() => {
			// Don't trigger if already loading
			if (isLoading) return;

			// Find the Load More button - look for button with onclick="loadMoreCases(this)"
			const loadMoreButton = document.querySelector('button[onclick*="loadMoreCases"]') ||
								   document.querySelector('.brag-book-gallery-load-more button');
			if (!loadMoreButton || loadMoreButton.disabled || loadMoreButton.style.display === 'none') {
				return;
			}

			// Check if button's container is hidden
			const buttonContainer = loadMoreButton.closest('.brag-book-gallery-load-more-container');
			if (buttonContainer && buttonContainer.style.display === 'none') {
				return;
			}

			// Calculate scroll position
			const scrollPosition = window.innerHeight + window.scrollY;
			const documentHeight = document.documentElement.offsetHeight;
			const triggerPoint = documentHeight - 800; // Trigger 800px before bottom

			// Check if we've scrolled far enough
			if (scrollPosition >= triggerPoint) {
				isLoading = true;

				// Trigger the load more function
				loadMoreButton.click();

				// Reset loading flag after a delay
				setTimeout(() => {
					isLoading = false;
				}, 1000);
			}
		}, 100); // 100ms debounce
	};

	// Add scroll event listener
	window.addEventListener('scroll', handleScroll, { passive: true });

	// Also check on resize
	window.addEventListener('resize', handleScroll, { passive: true });

	// Store reference for cleanup if needed
	window.infiniteScrollHandler = handleScroll;
};

/**
 * Immediately hide filter results on page load (before DOMContentLoaded)
 * This runs as soon as the script loads to prevent flash of content
 */
(function() {
	// Hide filter results immediately if they exist
	const hideFilterResults = () => {
		const resultsEl = document.querySelector('.brag-book-gallery-filter-results');
		if (resultsEl) {
			resultsEl.style.display = 'none !important';
		}
	};

	// Run immediately
	hideFilterResults();

	// Also run when DOM is ready (in case element loads later)
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', hideFilterResults);
	} else {
		hideFilterResults();
	}

	// Watch for the element being added to the DOM
	const observer = new MutationObserver((mutations) => {
		mutations.forEach((mutation) => {
			if (mutation.type === 'childList') {
				mutation.addedNodes.forEach((node) => {
					if (node.nodeType === 1 && node.classList && node.classList.contains('brag-book-gallery-filter-results')) {
						node.style.display = 'none !important';
					}
				});
			}
		});
	});

	// Start observing
	observer.observe(document.body || document.documentElement, {
		childList: true,
		subtree: true
	});
})();

/**
 * Global instances for utility managers
 */
let nudityManager; // Nudity warning manager instance
let phoneFormatter; // Phone number formatter instance
let allCasesData = []; // Cache for all loaded cases data
let currentDisplayedCases = 0; // Track how many cases are currently displayed

/**
 * Initialize case pagination system - load all data via XHR and manage display
 */
function initializeCasePagination() {

	// Check if we're on a cases page that should use pagination
	const caseGrid = document.querySelector('.brag-book-gallery-case-grid, .brag-book-gallery-cases-grid');

	if (!caseGrid) return;

	// Check if there are already cases rendered server-side
	const existingCases = caseGrid.querySelectorAll('.brag-book-gallery-case-card');
	currentDisplayedCases = existingCases.length;

	// Load all cases via AJAX for the current procedure
	loadAllCasesForPagination();
}

/**
 * Load all cases for the current procedure via AJAX
 */
async function loadAllCasesForPagination() {
	const activeLink = document.querySelector('.brag-book-gallery-nav-link.brag-book-gallery-active');
	if (!activeLink) return;

	const procedureIds = activeLink.dataset.procedureIds;
	const procedureName = activeLink.textContent.trim().replace(/\(\d+\)$/, '').trim();

	if (!procedureIds) return;

	try {
		// Get AJAX configuration
		const ajaxUrl = window.bragBookGalleryConfig?.ajaxUrl || '/wp-admin/admin-ajax.php';
		const nonce = window.bragBookGalleryConfig?.nonce || '';

		// Prepare request data to load ALL cases for this procedure
		const formData = new FormData();
		formData.append('action', 'brag_book_gallery_load_more_cases');
		formData.append('nonce', nonce);
		formData.append('procedure_ids', procedureIds);
		formData.append('procedure_name', procedureName);
		formData.append('load_all', '1'); // Signal to load all cases
		formData.append('has_nudity', activeLink.dataset.nudity === 'true' ? '1' : '0');

		const response = await fetchWithFreshNonce(ajaxUrl, {
			method: 'POST',
			body: formData
		});

		const result = await response.json();

		if (result.success && result.data) {
			// Store all cases data
			allCasesData = result.data;

			// Update load more button visibility
			updateLoadMoreButton();
		} else {
			console.error('Failed to load cases data:', result);
		}
	} catch (error) {
		console.error('Failed to load cases for pagination:', error);
	}
}

/**
 * Simplified load more function that uses server-side pagination
 */
window.loadMoreCasesFromCache = function(button) {

	// Disable button and show loading state
	button.disabled = true;
	const originalText = button.textContent;
	button.textContent = 'Loading...';

	// Get data from button attributes. The full view context (provider /
	// location / procedure) is stamped on the button by the server render and by
	// the provider/location filters, so pagination stays within the active view.
	const startPage = button.getAttribute('data-start-page') || '2';
	const procedureIds = button.getAttribute('data-procedure-ids') || '';
	const procedureName = button.getAttribute('data-procedure-name') || '';
	const termId = button.getAttribute('data-term-id') || '';
	const providerId = button.getAttribute('data-provider-id') || '';
	const providerSlug = button.getAttribute('data-provider-slug') || '';
	const lat = button.getAttribute('data-lat') || '';
	const lng = button.getAttribute('data-lng') || '';
	// Seeded shuffle for a randomised grid: the same seed keeps later pages in
	// the order the first page was drawn from.
	const randomSeed = button.getAttribute('data-random-seed') || '';

	// Get AJAX configuration
	const ajaxUrl = window.bragBookGalleryConfig?.ajaxUrl || '/wp-admin/admin-ajax.php';
	const nonce = window.bragBookGalleryConfig?.nonce || '';

	// Get current procedure context from active nav link (fallback when the
	// button has no explicit term id, e.g. legacy server renders).
	const activeLink = document.querySelector('.brag-book-gallery-nav-link.brag-book-gallery-active');
	const currentProcedureId = activeLink?.dataset.procedureId || '';
	const currentTermId = activeLink?.dataset.termId || '';

	// Prepare request data for server-side pagination
	const formData = new FormData();
	formData.append('action', 'brag_book_gallery_load_more_cases');
	formData.append('nonce', nonce);
	formData.append('start_page', startPage);
	formData.append('procedure_ids', procedureIds);
	formData.append('procedure_name', procedureName);
	formData.append('term_id', termId || currentTermId);
	formData.append('provider_id', providerId);
	formData.append('provider_slug', providerSlug);
	formData.append('lat', lat);
	formData.append('lng', lng);
	formData.append('random_seed', randomSeed);
	formData.append('current_procedure_id', currentProcedureId);
	formData.append('current_term_id', currentTermId);

	// Make AJAX request
	fetchWithFreshNonce(ajaxUrl, {
		method: 'POST',
		body: formData
	})
	.then(response => response.json())
	.then(result => {

		if (result.success && result.data && result.data.html) {
			// Find the cases grid container
			let container = document.querySelector('.brag-book-gallery-case-grid');
			if (!container) {
				container = document.querySelector('.brag-book-gallery-cases-grid');
			}

			if (container) {
				// Find the last case card and insert after it
				const lastCard = container.querySelector('.brag-book-gallery-case-card:last-child');
				if (lastCard) {
					lastCard.insertAdjacentHTML('afterend', result.data.html);
				} else {
					container.insertAdjacentHTML('beforeend', result.data.html);
				}

				// Update button for next page
				const nextPage = parseInt(startPage) + 1;
				button.setAttribute('data-start-page', nextPage.toString());

				// Check if there are more pages
				if (result.data.hasMore === false) {
					button.style.display = 'none';
				} else {
					button.disabled = false;
					button.textContent = originalText;
				}
			}
		} else {
			console.error('Load more failed:', result);
			button.disabled = false;
			button.textContent = originalText;
		}
	})
	.catch(error => {
		console.error('Load more error:', error);
		button.disabled = false;
		button.textContent = originalText;
	});
};

/**
 * Point the Load More button at a new view context, or restore the original.
 *
 * Called by the provider and location filters after they render page 1, so the
 * button continues paginating within the active filter instead of the original
 * (unfiltered) query. Passing `context = null` restores the button to the
 * server-rendered context it started with (used on filter reset).
 *
 * @param {Object|null} context - { procedureName, termId, providerId, providerSlug, lat, lng } or null to restore.
 * @param {boolean} hasMore - Whether more pages exist for the new context.
 */
window.bragBookGalleryUpdateLoadMoreContext = function(context, hasMore) {
	const button = document.querySelector('.brag-book-gallery-button--load-more');
	if (!button) return;

	// Snapshot the server-rendered context once, so a reset can restore it.
	if (!button.dataset.originalContext) {
		button.dataset.originalContext = JSON.stringify({
			startPage: button.getAttribute('data-start-page') || '2',
			procedureIds: button.getAttribute('data-procedure-ids') || '',
			procedureName: button.getAttribute('data-procedure-name') || '',
			termId: button.getAttribute('data-term-id') || '',
			providerId: button.getAttribute('data-provider-id') || '',
			providerSlug: button.getAttribute('data-provider-slug') || '',
			lat: button.getAttribute('data-lat') || '',
			lng: button.getAttribute('data-lng') || '',
			display: button.style.display || '',
		});
	}

	if (context === null) {
		const orig = JSON.parse(button.dataset.originalContext);
		button.setAttribute('data-start-page', orig.startPage);
		button.setAttribute('data-procedure-ids', orig.procedureIds);
		button.setAttribute('data-procedure-name', orig.procedureName);
		button.setAttribute('data-term-id', orig.termId);
		button.setAttribute('data-provider-id', orig.providerId);
		button.setAttribute('data-provider-slug', orig.providerSlug);
		button.setAttribute('data-lat', orig.lat);
		button.setAttribute('data-lng', orig.lng);
		button.style.display = orig.display;
		button.disabled = false;
		return;
	}

	// Apply the filter context and reset pagination to page 2.
	const termId = context.termId ?? '';
	button.setAttribute('data-start-page', '2');
	button.setAttribute('data-term-id', termId);
	button.setAttribute('data-procedure-ids', termId);
	if (context.procedureName !== undefined) {
		button.setAttribute('data-procedure-name', context.procedureName);
	}
	button.setAttribute('data-provider-id', context.providerId ?? '');
	button.setAttribute('data-provider-slug', context.providerSlug ?? '');
	button.setAttribute('data-lat', context.lat ?? '');
	button.setAttribute('data-lng', context.lng ?? '');
	button.disabled = false;
	button.style.display = hasMore ? '' : 'none';
};

/**
 * Update load more button visibility and state
 */
function updateLoadMoreButton() {
	const loadMoreBtn = document.querySelector('.brag-book-gallery-button--load-more');
	if (!loadMoreBtn) return;

	if (allCasesData.length > currentDisplayedCases) {
		loadMoreBtn.style.display = '';
		// Update the onclick to use our new cached function
		loadMoreBtn.setAttribute('onclick', 'loadMoreCasesFromCache(this)');
	} else {
		loadMoreBtn.style.display = 'none';
	}
}

document.addEventListener('DOMContentLoaded', () => {
	// Clean up any server-generated procedure badges first
	cleanupProcedureBadges();

	// Filter results element no longer used - removed

	// Remove old/legacy filter badges container
	const oldBadgesContainer = document.querySelector('.brag-book-gallery-filter-badges');
	if (oldBadgesContainer) {
		oldBadgesContainer.remove();
	}

	new BRAGbookGalleryApp();
	nudityManager = new NudityWarningManager();
	phoneFormatter = new PhoneFormatter();

	// Initialize carousels
	const carouselElements = document.querySelectorAll('.brag-book-gallery-carousel-wrapper');
	if (carouselElements.length > 0) {
		new Carousel({});
	}

	// Initialize procedure referrer tracking for combo procedures
	initializeProcedureReferrerTracking();

	// Mark grid as initialized after initial load animations
	const grid = document.querySelector('.brag-book-gallery-case-grid');
	if (grid) {
		setTimeout(() => {
			grid.classList.add('grid-initialized');
		}, 1000); // Wait for initial animations to complete

		// Apply saved grid preference if available and on desktop
		// Skip for tiles view which has fixed 2-column layout
		const isTilesView = grid.classList.contains('brag-book-gallery-case-grid--tiles');
		const isDesktop = window.innerWidth >= 1024;

		if (isDesktop && !isTilesView) {
			// Columns: a visitor's saved manual choice persists; otherwise fall back
			// to the configured gallery setting, then 2. localStorage is only ever
			// written by a manual button click (updateGridLayout).
			const columns = parseInt(localStorage.getItem('brag-book-gallery-grid-columns'))
				|| parseInt(window.bragBookGalleryConfig?.columns)
				|| 2;
			grid.setAttribute('data-columns', columns);

			// Update button states to match.
			const buttons = document.querySelectorAll('.brag-book-gallery-grid-btn');
			buttons.forEach(btn => {
				const btnCols = parseInt(btn.dataset.columns);
				if (btnCols === columns) {
					btn.classList.add('active');
				} else {
					btn.classList.remove('active');
				}
			});
		}
	}

	// Initialize infinite scroll if enabled
	initInfiniteScroll();
});

// Initialize on page load
document.addEventListener('DOMContentLoaded', function() {
	// Initialize filters after a brief delay to ensure DOM is ready.
	// window.bragBookCompleteDataset is set by the inline script emitted from
	// Gallery_Handler::render_gallery_html — no need for a fallback path.
	setTimeout(function() {
		initializeProcedureFilters();

		// Case navigation is now handled with anchor links, no JavaScript needed

		// Check if we need to load a case on initial page load
		const wrapper = document.querySelector('.brag-book-gallery-wrapper');
		if (wrapper && wrapper.dataset.initialCaseId) {
			const caseId = wrapper.dataset.initialCaseId;
			// Extract procedure slug from URL - it's the segment before the case ID
			// URL format: /gallery/procedure-slug/case-id
			const pathSegments = window.location.pathname.split('/').filter(s => s);
			// Find the segment before the last one (case ID)
			const procedureSlug = pathSegments.length > 2 ? pathSegments[pathSegments.length - 2] : '';

			// Try to get the procedure name from the sidebar data
			let procedureName = '';

			// First try to get from active sidebar link (if it exists and is already marked active)
			const activeLink = document.querySelector(`.brag-book-gallery-nav-link[data-procedure="${procedureSlug}"]`);
			if (activeLink) {
				const label = activeLink.querySelector('.brag-book-gallery-filter-option-label');
				if (label) {
					procedureName = label.textContent.trim();
				}
			}

			// If not found in DOM, lookup in sidebar data
			if (!procedureName && window.bragBookGalleryConfig && window.bragBookGalleryConfig.sidebarData) {
				const sidebarData = window.bragBookGalleryConfig.sidebarData;
				// Search through categories for the procedure
				for (const category of Object.values(sidebarData)) {
					if (category.procedures) {
						for (const procedure of category.procedures) {
							if (procedure.slug === procedureSlug) {
								procedureName = procedure.name;
								break;
							}
						}
					}
					if (procedureName) break;
				}
			}

			// Try to find the case card to get procedure IDs
			let procedureIds = '';
			setTimeout(() => {
				const caseCard = document.querySelector(`.brag-book-gallery-case-card[data-case-id="${caseId}"]`);
				if (caseCard && caseCard.dataset.procedureIds) {
					procedureIds = caseCard.dataset.procedureIds;
				}

				window.loadCaseDetailsWithName(caseId, '', procedureSlug, procedureName, procedureIds);
			}, 200);
		}
	}, 100);
});

// Handle details toggle event
document.addEventListener('toggle', function(e) {
	if (e.target.id === 'procedure-filters-details') {
		const details = e.target;
		if (details.open && !details.dataset.initialized) {
			generateProcedureFilterOptions();
			details.dataset.initialized = 'true';
		}
	}
});

// Close details when clicking outside
document.addEventListener('click', function(e) {
	// Handle badge remove button clicks
	const badgeRemoveButton = e.target.closest('.brag-book-gallery-badge-remove');
	if (badgeRemoveButton) {
		e.preventDefault();
		const badge = badgeRemoveButton.closest('.brag-book-gallery-filter-badge');
		if (badge) {
			const filterType = badge.getAttribute('data-filter-type');
			const filterValue = badge.getAttribute('data-filter-value');
			if (filterType && filterValue) {
				removeFilterBadge(filterType, filterValue);
			}
		}
		return;
	}

	// Close filter dropdown when clicking outside
	const details = document.getElementById('procedure-filters-details');
	const panel = document.querySelector('.brag-book-gallery-filter-dropdown__panel');

	if (details && details.open && panel) {
		if (!details.contains(e.target) && !panel.contains(e.target)) {
			details.open = false;
		}
	}
});
