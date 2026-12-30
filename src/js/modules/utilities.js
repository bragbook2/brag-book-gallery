/**
 * Nudity Warning Manager
 * Handles nudity warnings and acceptance state
 */
class NudityWarningManager {
	constructor() {
		this.nudityAccepted = false;
		this.storageKey = 'brag-book-gallery-nudity-accepted';

		// Check acceptance status BEFORE DOM loads to prevent flash
		this.checkInitialAcceptance();
		this.init();
	}

	checkInitialAcceptance() {
		// Check localStorage immediately
		try {
			const stored = localStorage.getItem(this.storageKey);
			this.nudityAccepted = stored === 'true';

			// Add class to body immediately if accepted
			if (this.nudityAccepted) {
				document.body.classList.add('nudity-accepted');
			}
		} catch (e) {
			console.warn('Could not load nudity acceptance status from localStorage:', e);
			this.nudityAccepted = false;
		}
	}

	init() {
		this.setupEventListeners();
	}

	saveAcceptanceStatus() {
		try {
			localStorage.setItem(this.storageKey, 'true');
		} catch (e) {
			console.warn('Could not save nudity acceptance status to localStorage:', e);
		}
	}

	setupEventListeners() {
		// Add click event listeners to all Proceed buttons in nudity warnings
		document.addEventListener('click', (e) => {
			if (e.target.matches('.brag-book-gallery-nudity-warning-button')) {
				this.handleProceedButtonClick(e.target);
			}
			// Prevent clicks on nudity warning overlay from bubbling to underlying elements
			else if (e.target.matches('.brag-book-gallery-nudity-warning') ||
					 e.target.closest('.brag-book-gallery-nudity-warning')) {
				// Only prevent if not clicking the proceed button or decline link
				if (!e.target.closest('.brag-book-gallery-nudity-warning-button') &&
					!e.target.closest('.brag-book-gallery-nudity-warning-decline')) {
					e.stopPropagation();
					e.preventDefault();
				}
			}
		});
	}

	handleProceedButtonClick(button) {
		// Mark nudity as accepted globally
		this.nudityAccepted = true;
		this.saveAcceptanceStatus();

		// Add class to body for CSS hiding
		document.body.classList.add('nudity-accepted');

		// Animate the removal for smooth transition
		this.animateRemoval();
	}

	animateRemoval() {
		const allNudityWarnings = document.querySelectorAll('.brag-book-gallery-nudity-warning');
		const allBlurredImages = document.querySelectorAll('.brag-book-gallery-nudity-blur');

		allNudityWarnings.forEach(nudityWarning => {
			nudityWarning.style.transition = 'opacity 0.5s ease-out';
			nudityWarning.style.opacity = '0';
			setTimeout(() => {
				nudityWarning.style.display = 'none';
			}, 500);
		});

		allBlurredImages.forEach(blurredImage => {
			blurredImage.style.transition = 'filter 0.5s ease-out';
			blurredImage.style.filter = 'blur(0px)';
		});
	}

	// Method to reset acceptance - call this from browser console
	resetAcceptance() {
		this.nudityAccepted = false;
		try {
			localStorage.removeItem(this.storageKey);
			document.body.classList.remove('nudity-accepted');
		} catch (e) {
			console.warn('Could not remove nudity acceptance status from localStorage:', e);
		}
	}
}

/**
 * Phone Number Formatter
 * Formats phone inputs to (000) 000-0000 format
 */
class PhoneFormatter {
	constructor() {
		this.init();
	}

	init() {
		// Find all phone inputs with data-phone-format attribute
		const phoneInputs = document.querySelectorAll('[data-phone-format="true"]');

		phoneInputs.forEach(input => {
			this.setupPhoneInput(input);
		});
	}

	setupPhoneInput(input) {
		// Format on input
		input.addEventListener('input', (e) => {
			this.formatPhoneNumber(e.target);
		});

		// Handle paste
		input.addEventListener('paste', (e) => {
			setTimeout(() => {
				this.formatPhoneNumber(e.target);
			}, 0);
		});

		// Prevent non-numeric input except for formatting characters
		input.addEventListener('keypress', (e) => {
			const char = String.fromCharCode(e.which);
			if (!/[0-9]/.test(char) && e.which !== 8 && e.which !== 46) {
				e.preventDefault();
			}
		});
	}

	formatPhoneNumber(input) {
		// Remove all non-digits
		let value = input.value.replace(/\D/g, '');

		// Limit to 10 digits
		value = value.substring(0, 10);

		// Format the number
		let formattedValue = '';

		if (value.length > 0) {
			if (value.length <= 3) {
				formattedValue = `(${value}`;
			} else if (value.length <= 6) {
				formattedValue = `(${value.substring(0, 3)}) ${value.substring(3)}`;
			} else {
				formattedValue = `(${value.substring(0, 3)}) ${value.substring(3, 6)}-${value.substring(6, 10)}`;
			}
		}

		// Update input value
		input.value = formattedValue;

		// Update validity
		if (value.length === 10) {
			input.setCustomValidity('');
		} else if (input.hasAttribute('required') && value.length > 0) {
			input.setCustomValidity('Please enter a complete 10-digit phone number');
		}
	}
}

/**
 * Escape a value for interpolation into HTML.
 *
 * Escapes quotes as well as angle brackets, so the result is safe in a quoted
 * attribute value as well as in a text node. Several modules previously each
 * carried their own copy of this, and the textContent/innerHTML variants among
 * them left quotes intact — fine in a text node, but able to break out of an
 * attribute. Use this one everywhere.
 *
 * @param {*} value - Value to escape; non-strings are coerced.
 * @returns {string} Escaped text, or an empty string for null/undefined.
 */
function escapeHtml(value) {
	if (value === null || value === undefined) {
		return '';
	}

	return String(value)
		.replace(/&/g, '&amp;')
		.replace(/</g, '&lt;')
		.replace(/>/g, '&gt;')
		.replace(/"/g, '&quot;')
		.replace(/'/g, '&#039;');
}

/**
 * Set a favorite button's saved state.
 *
 * data-favorited drives the styling; aria-pressed tells assistive technology.
 * Case cards carry data-favorited too, and aria-pressed is only valid on a button.
 *
 * @param {HTMLElement} element Favorite button or case card.
 * @param {boolean}     isSaved Whether the case is in the favorites.
 */
function setFavorited(element, isSaved) {
	element.dataset.favorited = String(isSaved);
	if (element.tagName === 'BUTTON') {
		element.setAttribute('aria-pressed', String(isSaved));
	}
}

/**
 * Send an AJAX request, and repeat it once if its nonce had expired.
 *
 * A page cache can serve a page for longer than its nonce lives. The server
 * then rejects the request before acting on it and returns a fresh nonce in a
 * header, so the repeat cannot send anything twice.
 *
 * @param {string}      url     The admin-ajax.php URL.
 * @param {RequestInit} options Fetch options; body must be FormData or URLSearchParams.
 * @returns {Promise<Response>} The response to use.
 */
async function fetchWithFreshNonce(url, options) {
	const response = await fetch(url, options);
	const freshNonce = response.headers.get('X-BRAGBook-Nonce');
	if (!freshNonce) {
		return response;
	}

	if (window.bragBookGalleryConfig) {
		window.bragBookGalleryConfig.nonce = freshNonce;
		// The consultation handler accepts the gallery nonce too.
		window.bragBookGalleryConfig.consultation_nonce = freshNonce;
	}
	options.body.set('nonce', freshNonce);
	return fetch(url, options);
}

const prefersReducedMotion = () =>
	window.matchMedia('(prefers-reduced-motion: reduce)').matches;

// An explicit scroll behavior overrides the CSS reduced-motion rule, so scroll
// calls ask here instead of passing 'smooth'.
const scrollBehavior = () => (prefersReducedMotion() ? 'auto' : 'smooth');

export {
	NudityWarningManager,
	PhoneFormatter,
	escapeHtml,
	setFavorited,
	fetchWithFreshNonce,
	prefersReducedMotion,
	scrollBehavior,
};
