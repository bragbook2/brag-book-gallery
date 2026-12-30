/******/ (function() { // webpackBootstrap
/******/ 	"use strict";
/******/ 	var __webpack_modules__ = ({

/***/ "./src/js/modules/dialog.js":
/*!**********************************!*\
  !*** ./src/js/modules/dialog.js ***!
  \**********************************/
/***/ (function(__unused_webpack_module, __webpack_exports__, __webpack_require__) {

__webpack_require__.r(__webpack_exports__);
/**
 * Dialog Component
 * Reusable dialog/modal component using native HTML dialog element
 * Provides accessibility, keyboard navigation, and backdrop click handling
 */
class Dialog {
  /**
   * Initialize a new dialog instance
   * @param {string} dialogId - The ID of the dialog element
   * @param {Object} options - Configuration options
   * @param {boolean} options.closeOnBackdrop - Close dialog when clicking backdrop (default: true)
   * @param {boolean} options.closeOnEscape - Close dialog when pressing ESC (default: true)
   * @param {Function} options.onOpen - Callback when dialog opens
   * @param {Function} options.onClose - Callback when dialog closes
   */
  constructor(dialogId, options = {}) {
    // Get dialog element from DOM
    this.dialog = document.getElementById(dialogId);

    // Find all close buttons within the dialog
    this.closeButtons = this.dialog?.querySelectorAll('[data-action*="close"]');

    // Merge options with defaults
    this.options = {
      closeOnBackdrop: options.closeOnBackdrop !== false,
      // Default: true
      closeOnEscape: options.closeOnEscape !== false,
      // Default: true
      onOpen: options.onOpen || (() => {}),
      // Open callback
      onClose: options.onClose || (() => {}),
      // Close callback
      ...options
    };

    // Initialize only if dialog element exists
    if (this.dialog) {
      this.init();
    }
  }

  /**
   * Initialize the dialog - sets up all event listeners
   */
  init() {
    this.setupEventListeners();
  }

  /**
   * Set up all event listeners for dialog interaction
   */
  setupEventListeners() {
    // Handle close button clicks
    this.closeButtons?.forEach(button => {
      button.addEventListener('click', e => {
        // Prevent default behavior and event bubbling
        e.preventDefault();
        e.stopPropagation();
        this.close();
      });
    });

    // Handle backdrop clicks (light dismiss)
    if (this.options.closeOnBackdrop && this.dialog) {
      // Native dialog elements pass backdrop clicks to the dialog element
      // Only close if clicking the dialog itself, not its children
      this.dialog.addEventListener('click', e => {
        if (e.target === this.dialog) {
          this.close();
        }
      });
    }

    // Handle ESC key press using native dialog 'cancel' event
    if (this.options.closeOnEscape && this.dialog) {
      this.dialog.addEventListener('cancel', e => {
        // Prevent default ESC behavior and handle it ourselves
        e.preventDefault();
        this.close();
      });
    }
  }

  /**
   * Open the dialog modal
   */
  open() {
    // Exit early if dialog doesn't exist
    if (!this.dialog) return;
    try {
      // Use native showModal() for proper modal behavior
      // This handles backdrop, focus trapping, and accessibility
      this.dialog.showModal();

      // Prevent background scrolling during modal display
      document.body.style.overflow = 'hidden';

      // Execute open callback
      this.options.onOpen();
    } catch (error) {
      // Fallback for older browsers without native dialog support
      console.error('Error opening dialog:', error);
      this.dialog.setAttribute('open', '');
      this.dialog.style.display = 'block';
      document.body.style.overflow = 'hidden';
      this.options.onOpen();
    }
  }

  /**
   * Close the dialog modal
   */
  close() {
    // Exit early if dialog doesn't exist
    if (!this.dialog) return;
    try {
      // Use native close() method for proper cleanup
      // This handles focus restoration and accessibility
      this.dialog.close();

      // Restore background scrolling
      document.body.style.overflow = '';

      // Clear any forced display styles
      this.dialog.style.display = '';

      // Execute close callback
      this.options.onClose();
    } catch (error) {
      // Fallback for older browsers without native dialog support
      console.error('Error closing dialog:', error);
      this.dialog.removeAttribute('open');
      this.dialog.style.display = 'none';
      document.body.style.overflow = '';
      this.options.onClose();
    }
  }

  /**
   * Check if the dialog is currently open
   * @returns {boolean} True if dialog is open
   */
  isOpen() {
    // Check both native 'open' property and fallback attribute
    return this.dialog?.open || this.dialog?.hasAttribute('open');
  }
}
/* harmony default export */ __webpack_exports__["default"] = (Dialog);

/***/ }),

/***/ "./src/js/modules/sync-dialog.js":
/*!***************************************!*\
  !*** ./src/js/modules/sync-dialog.js ***!
  \***************************************/
/***/ (function(__unused_webpack_module, __webpack_exports__, __webpack_require__) {

__webpack_require__.r(__webpack_exports__);
/* harmony export */ __webpack_require__.d(__webpack_exports__, {
/* harmony export */   SyncDialog: function() { return /* binding */ SyncDialog; },
/* harmony export */   syncDialog: function() { return /* binding */ syncDialog; }
/* harmony export */ });
/* harmony import */ var _dialog_js__WEBPACK_IMPORTED_MODULE_0__ = __webpack_require__(/*! ./dialog.js */ "./src/js/modules/dialog.js");
/* harmony import */ var _utilities_js__WEBPACK_IMPORTED_MODULE_1__ = __webpack_require__(/*! ./utilities.js */ "./src/js/modules/utilities.js");
/**
 * Sync Dialog Module
 *
 * Creates and manages dialog notifications for sync operations.
 * Replaces WordPress-style notices with native HTML <dialog> elements
 * for better UX and consistency.
 *
 * @package    BRAGBookGallery
 * @subpackage Admin\Sync
 * @since      3.3.0
 */




/**
 * Sync Dialog Manager Class
 *
 * Handles creation and display of dialog notifications for sync operations
 * including success, error, warning, and info messages.
 *
 * @since 3.3.0
 */
class SyncDialog {
  /**
   * Constructor
   *
   * @since 3.3.0
   */
  constructor() {
    this.activeDialogs = new Map();
    this.dialogCounter = 0;
  }

  /**
   * Show a dialog notification
   *
   * @since 3.3.0
   *
   * @param {string} type - Dialog type (success, error, warning, info)
   * @param {string} title - Dialog title
   * @param {string} message - Dialog message
   * @param {Object} options - Additional options
   * @param {boolean} options.autoClose - Auto-close after delay (default: true for success)
   * @param {number} options.delay - Auto-close delay in ms (default: 5000)
   * @param {Function} options.onClose - Callback when dialog closes
   *
   * @return {string} Dialog ID
   */
  show(type, title, message, options = {}) {
    // Generate unique dialog ID
    const dialogId = `sync-dialog-${++this.dialogCounter}`;

    // Default options
    const defaultOptions = {
      autoClose: type === 'success',
      delay: 5000,
      onClose: null
    };
    const settings = {
      ...defaultOptions,
      ...options
    };

    // Create dialog element
    const dialogElement = this.createDialogElement(dialogId, type, title, message);

    // Append to body
    document.body.appendChild(dialogElement);

    // Initialize Dialog instance
    const dialog = new _dialog_js__WEBPACK_IMPORTED_MODULE_0__["default"](dialogId, {
      closeOnBackdrop: true,
      closeOnEscape: true,
      onClose: () => {
        // Remove dialog from DOM after closing
        setTimeout(() => {
          dialogElement.remove();
          this.activeDialogs.delete(dialogId);
        }, 300);

        // Call custom onClose callback
        if (settings.onClose) {
          settings.onClose();
        }
      }
    });

    // Store dialog instance
    this.activeDialogs.set(dialogId, dialog);

    // Open dialog
    dialog.open();

    // Auto-close if configured
    if (settings.autoClose) {
      setTimeout(() => {
        if (dialog.isOpen()) {
          dialog.close();
        }
      }, settings.delay);
    }
    return dialogId;
  }

  /**
   * Show success dialog
   *
   * @since 3.3.0
   *
   * @param {string} title - Dialog title
   * @param {string} message - Dialog message
   * @param {Object} options - Additional options
   *
   * @return {string} Dialog ID
   */
  showSuccess(title, message, options = {}) {
    return this.show('success', title, message, options);
  }

  /**
   * Show error dialog
   *
   * @since 3.3.0
   *
   * @param {string} title - Dialog title
   * @param {string} message - Dialog message
   * @param {Object} options - Additional options
   *
   * @return {string} Dialog ID
   */
  showError(title, message, options = {}) {
    return this.show('error', title, message, {
      autoClose: false,
      ...options
    });
  }

  /**
   * Show warning dialog
   *
   * @since 3.3.0
   *
   * @param {string} title - Dialog title
   * @param {string} message - Dialog message
   * @param {Object} options - Additional options
   *
   * @return {string} Dialog ID
   */
  showWarning(title, message, options = {}) {
    return this.show('warning', title, message, {
      autoClose: false,
      ...options
    });
  }

  /**
   * Show info dialog
   *
   * @since 3.3.0
   *
   * @param {string} title - Dialog title
   * @param {string} message - Dialog message
   * @param {Object} options - Additional options
   *
   * @return {string} Dialog ID
   */
  showInfo(title, message, options = {}) {
    return this.show('info', title, message, options);
  }

  /**
   * Show confirmation dialog
   *
   * @since 3.3.0
   *
   * @param {string} title - Dialog title
   * @param {string} message - Dialog message
   * @param {Object} options - Additional options
   * @param {Function} options.onConfirm - Callback when confirmed
   * @param {Function} options.onCancel - Callback when cancelled
   * @param {string} options.confirmText - Confirm button text (default: 'Confirm')
   * @param {string} options.cancelText - Cancel button text (default: 'Cancel')
   *
   * @return {string} Dialog ID
   */
  showConfirm(title, message, options = {}) {
    // Generate unique dialog ID
    const dialogId = `sync-confirm-dialog-${++this.dialogCounter}`;

    // Default options
    const defaultOptions = {
      onConfirm: null,
      onCancel: null,
      confirmText: 'Confirm',
      cancelText: 'Cancel',
      confirmButtonClass: 'button-danger'
    };
    const settings = {
      ...defaultOptions,
      ...options
    };

    // Create confirm dialog element
    const dialogElement = this.createConfirmDialogElement(dialogId, title, message, settings);

    // Append to body
    document.body.appendChild(dialogElement);

    // Initialize Dialog instance
    const dialog = new _dialog_js__WEBPACK_IMPORTED_MODULE_0__["default"](dialogId, {
      closeOnBackdrop: true,
      closeOnEscape: true,
      onClose: () => {
        // Remove dialog from DOM after closing
        setTimeout(() => {
          dialogElement.remove();
          this.activeDialogs.delete(dialogId);
        }, 300);
      }
    });

    // Store dialog instance
    this.activeDialogs.set(dialogId, dialog);

    // Bind confirm/cancel buttons
    const confirmBtn = dialogElement.querySelector('[data-action="confirm"]');
    const cancelBtn = dialogElement.querySelector('[data-action="cancel"]');
    if (confirmBtn) {
      confirmBtn.addEventListener('click', () => {
        if (settings.onConfirm) {
          settings.onConfirm();
        }
        dialog.close();
      });
    }
    if (cancelBtn) {
      cancelBtn.addEventListener('click', () => {
        if (settings.onCancel) {
          settings.onCancel();
        }
        dialog.close();
      });
    }

    // Open dialog
    dialog.open();
    return dialogId;
  }

  /**
   * Close a specific dialog
   *
   * @since 3.3.0
   *
   * @param {string} dialogId - Dialog ID to close
   *
   * @return {void}
   */
  close(dialogId) {
    const dialog = this.activeDialogs.get(dialogId);
    if (dialog) {
      dialog.close();
    }
  }

  /**
   * Close all active dialogs
   *
   * @since 3.3.0
   *
   * @return {void}
   */
  closeAll() {
    this.activeDialogs.forEach(dialog => {
      dialog.close();
    });
  }

  /**
   * Create dialog HTML element
   *
   * @since 3.3.0
   * @private
   *
   * @param {string} dialogId - Dialog ID
   * @param {string} type - Dialog type (success, error, warning, info)
   * @param {string} title - Dialog title
   * @param {string} message - Dialog message
   *
   * @return {HTMLDialogElement} Dialog element
   */
  createDialogElement(dialogId, type, title, message) {
    const dialog = document.createElement('dialog');
    dialog.id = dialogId;
    dialog.className = `brag-book-gallery-dialog brag-book-gallery-dialog-${type}`;

    // Get icon for dialog type
    const icon = this.getDialogIcon(type);
    dialog.innerHTML = `
			<div class="brag-book-gallery-dialog-content">
				<div class="brag-book-gallery-dialog-header">
					<h3 class="brag-book-gallery-dialog-title">${(0,_utilities_js__WEBPACK_IMPORTED_MODULE_1__.escapeHtml)(title)}</h3>
					<button type="button" class="brag-book-gallery-dialog-close" data-action="close" aria-label="Close dialog">
						<span class="dashicons dashicons-no-alt"></span>
					</button>
				</div>
				<div class="brag-book-gallery-dialog-body">
					<div class="brag-book-gallery-dialog-icon">
						<span class="dashicons dashicons-${icon}"></span>
					</div>
					<div class="brag-book-gallery-dialog-message">
						${(0,_utilities_js__WEBPACK_IMPORTED_MODULE_1__.escapeHtml)(message)}
					</div>
				</div>
				<div class="brag-book-gallery-dialog-footer">
					<button type="button" class="button button-primary" data-action="close">OK</button>
				</div>
			</div>
		`;
    return dialog;
  }

  /**
   * Create confirmation dialog HTML element
   *
   * @since 3.3.0
   * @private
   *
   * @param {string} dialogId - Dialog ID
   * @param {string} title - Dialog title
   * @param {string} message - Dialog message
   * @param {Object} options - Dialog options
   *
   * @return {HTMLDialogElement} Dialog element
   */
  createConfirmDialogElement(dialogId, title, message, options) {
    const dialog = document.createElement('dialog');
    dialog.id = dialogId;
    dialog.className = 'brag-book-gallery-dialog brag-book-gallery-dialog-danger';
    dialog.innerHTML = `
			<div class="brag-book-gallery-dialog-content">
				<div class="brag-book-gallery-dialog-header">
					<h3 class="brag-book-gallery-dialog-title">${(0,_utilities_js__WEBPACK_IMPORTED_MODULE_1__.escapeHtml)(title)}</h3>
					<button type="button" class="brag-book-gallery-dialog-close" data-action="close" aria-label="Close dialog">
						<span class="dashicons dashicons-no-alt"></span>
					</button>
				</div>
				<div class="brag-book-gallery-dialog-body">
					<div class="brag-book-gallery-dialog-icon">
						<span class="dashicons dashicons-warning"></span>
					</div>
					<div class="brag-book-gallery-dialog-message">
						${(0,_utilities_js__WEBPACK_IMPORTED_MODULE_1__.escapeHtml)(message)}
					</div>
				</div>
				<div class="brag-book-gallery-dialog-footer">
					<button type="button" class="button button-secondary" data-action="cancel">
						${(0,_utilities_js__WEBPACK_IMPORTED_MODULE_1__.escapeHtml)(options.cancelText)}
					</button>
					<button type="button" class="button ${options.confirmButtonClass}" data-action="confirm">
						${(0,_utilities_js__WEBPACK_IMPORTED_MODULE_1__.escapeHtml)(options.confirmText)}
					</button>
				</div>
			</div>
		`;
    return dialog;
  }

  /**
   * Get dashicon name for dialog type
   *
   * @since 3.3.0
   * @private
   *
   * @param {string} type - Dialog type
   *
   * @return {string} Dashicon name
   */
  getDialogIcon(type) {
    const icons = {
      success: 'yes-alt',
      error: 'dismiss',
      warning: 'warning',
      info: 'info'
    };
    return icons[type] || 'info';
  }
}

/**
 * Global sync dialog instance
 *
 * @since 3.3.0
 * @type {SyncDialog}
 */
const syncDialog = new SyncDialog();
/* harmony default export */ __webpack_exports__["default"] = (SyncDialog);

/***/ }),

/***/ "./src/js/modules/utilities.js":
/*!*************************************!*\
  !*** ./src/js/modules/utilities.js ***!
  \*************************************/
/***/ (function(__unused_webpack_module, __webpack_exports__, __webpack_require__) {

__webpack_require__.r(__webpack_exports__);
/* harmony export */ __webpack_require__.d(__webpack_exports__, {
/* harmony export */   NudityWarningManager: function() { return /* binding */ NudityWarningManager; },
/* harmony export */   PhoneFormatter: function() { return /* binding */ PhoneFormatter; },
/* harmony export */   escapeHtml: function() { return /* binding */ escapeHtml; },
/* harmony export */   fetchWithFreshNonce: function() { return /* binding */ fetchWithFreshNonce; },
/* harmony export */   prefersReducedMotion: function() { return /* binding */ prefersReducedMotion; },
/* harmony export */   scrollBehavior: function() { return /* binding */ scrollBehavior; },
/* harmony export */   setFavorited: function() { return /* binding */ setFavorited; }
/* harmony export */ });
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
    document.addEventListener('click', e => {
      if (e.target.matches('.brag-book-gallery-nudity-warning-button')) {
        this.handleProceedButtonClick(e.target);
      }
      // Prevent clicks on nudity warning overlay from bubbling to underlying elements
      else if (e.target.matches('.brag-book-gallery-nudity-warning') || e.target.closest('.brag-book-gallery-nudity-warning')) {
        // Only prevent if not clicking the proceed button or decline link
        if (!e.target.closest('.brag-book-gallery-nudity-warning-button') && !e.target.closest('.brag-book-gallery-nudity-warning-decline')) {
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
    input.addEventListener('input', e => {
      this.formatPhoneNumber(e.target);
    });

    // Handle paste
    input.addEventListener('paste', e => {
      setTimeout(() => {
        this.formatPhoneNumber(e.target);
      }, 0);
    });

    // Prevent non-numeric input except for formatting characters
    input.addEventListener('keypress', e => {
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
  return String(value).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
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
const prefersReducedMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

// An explicit scroll behavior overrides the CSS reduced-motion rule, so scroll
// calls ask here instead of passing 'smooth'.
const scrollBehavior = () => prefersReducedMotion() ? 'auto' : 'smooth';


/***/ })

/******/ 	});
/************************************************************************/
/******/ 	// The module cache
/******/ 	var __webpack_module_cache__ = {};
/******/ 	
/******/ 	// The require function
/******/ 	function __webpack_require__(moduleId) {
/******/ 		// Check if module is in cache
/******/ 		var cachedModule = __webpack_module_cache__[moduleId];
/******/ 		if (cachedModule !== undefined) {
/******/ 			return cachedModule.exports;
/******/ 		}
/******/ 		// Create a new module (and put it into the cache)
/******/ 		var module = __webpack_module_cache__[moduleId] = {
/******/ 			// no module.id needed
/******/ 			// no module.loaded needed
/******/ 			exports: {}
/******/ 		};
/******/ 	
/******/ 		// Execute the module function
/******/ 		if (!(moduleId in __webpack_modules__)) {
/******/ 			delete __webpack_module_cache__[moduleId];
/******/ 			var e = new Error("Cannot find module '" + moduleId + "'");
/******/ 			e.code = 'MODULE_NOT_FOUND';
/******/ 			throw e;
/******/ 		}
/******/ 		__webpack_modules__[moduleId](module, module.exports, __webpack_require__);
/******/ 	
/******/ 		// Return the exports of the module
/******/ 		return module.exports;
/******/ 	}
/******/ 	
/************************************************************************/
/******/ 	/* webpack/runtime/define property getters */
/******/ 	!function() {
/******/ 		// define getter functions for harmony exports
/******/ 		__webpack_require__.d = function(exports, definition) {
/******/ 			for(var key in definition) {
/******/ 				if(__webpack_require__.o(definition, key) && !__webpack_require__.o(exports, key)) {
/******/ 					Object.defineProperty(exports, key, { enumerable: true, get: definition[key] });
/******/ 				}
/******/ 			}
/******/ 		};
/******/ 	}();
/******/ 	
/******/ 	/* webpack/runtime/hasOwnProperty shorthand */
/******/ 	!function() {
/******/ 		__webpack_require__.o = function(obj, prop) { return Object.prototype.hasOwnProperty.call(obj, prop); }
/******/ 	}();
/******/ 	
/******/ 	/* webpack/runtime/make namespace object */
/******/ 	!function() {
/******/ 		// define __esModule on exports
/******/ 		__webpack_require__.r = function(exports) {
/******/ 			if(typeof Symbol !== 'undefined' && Symbol.toStringTag) {
/******/ 				Object.defineProperty(exports, Symbol.toStringTag, { value: 'Module' });
/******/ 			}
/******/ 			Object.defineProperty(exports, '__esModule', { value: true });
/******/ 		};
/******/ 	}();
/******/ 	
/************************************************************************/
var __webpack_exports__ = {};
// This entry needs to be wrapped in an IIFE because it needs to be isolated against other modules in the chunk.
!function() {
/*!******************************!*\
  !*** ./src/js/stage-sync.js ***!
  \******************************/
__webpack_require__.r(__webpack_exports__);
/* harmony import */ var _modules_sync_dialog_js__WEBPACK_IMPORTED_MODULE_0__ = __webpack_require__(/*! ./modules/sync-dialog.js */ "./src/js/modules/sync-dialog.js");
/**
 * Stage-Based Sync Handler
 *
 * Handles stage-based synchronization UI and interactions
 *
 * @package BRAGBookGallery
 * @since 3.3.0
 */





/**
 * Stage Sync Manager
 */
class StageSyncManager {
  constructor() {
    // UI Elements
    this.stage1Btn = document.getElementById('stage-1-btn');
    this.stage2Btn = document.getElementById('stage-2-btn');
    this.stage3Btn = document.getElementById('stage-3-btn');
    this.stage4Btn = document.getElementById('stage-4-btn');
    this.tabletToggle = document.getElementById('sync-tablet-toggle');
    this.fullSyncBtn = document.getElementById('full-sync-btn');
    this.stopSyncBtn = document.getElementById('stop-sync-btn');
    this.deleteSyncDataBtn = document.getElementById('delete-sync-data-btn');
    this.deleteManifestBtn = document.getElementById('delete-manifest-btn');
    this.clearStage3StatusBtn = document.getElementById('clear-stage3-status-btn');
    this.syncDataStatus = document.getElementById('sync-data-status');
    this.syncDataDate = document.getElementById('sync-data-date');
    this.manifestStatus = document.getElementById('manifest-status');
    this.manifestDate = document.getElementById('manifest-date');
    this.stageProgress = document.getElementById('stage-progress');
    this.stageProgressFill = document.getElementById('stage-progress-fill');
    this.stageProgressText = document.getElementById('stage-progress-text');
    this.stageProgressTimer = document.getElementById('stage-progress-timer');
    this.manifestPreview = document.getElementById('manifest-preview');
    this.manifestPreviewContent = document.getElementById('manifest-preview-content');
    this.stage1Status = document.getElementById('stage1-status');
    this.stage1StatusContent = document.getElementById('stage1-status-content');
    this.stage3Status = document.getElementById('stage3-status');
    this.stage3StatusContent = document.getElementById('stage3-status-content');
    this.stage4Status = document.getElementById('stage4-status');
    this.stage4StatusContent = document.getElementById('stage4-status-content');

    // Orphan detection elements
    this.orphanPanel = document.getElementById('orphan-detection-panel');
    this.orphanContent = document.getElementById('orphan-detection-content');
    this.orphanActions = document.getElementById('orphan-actions');
    this.deleteOrphansBtn = document.getElementById('delete-orphans-btn');
    this.skipOrphansBtn = document.getElementById('skip-orphans-btn');
    this.orphanResult = document.getElementById('orphan-result');

    // Stored orphan data for deletion
    this.detectedOrphans = [];
    this._isRunning = false;
    this.shouldStop = false;
    this.currentProgressInterval = null;
    this.syncStartTime = null;
    this.syncTimerInterval = null;

    // Create sync warning banner
    this.syncWarningBanner = this.createSyncWarningBanner();

    // Beforeunload handler to prevent leaving during sync
    window.addEventListener('beforeunload', e => {
      if (this._isRunning) {
        e.preventDefault();
        e.returnValue = '';
      }
    });
    this.init();
  }
  get isRunning() {
    return this._isRunning;
  }
  set isRunning(value) {
    const wasRunning = this._isRunning;
    this._isRunning = value;
    this.setSyncWarningVisible(value);

    // Notify sync-admin status card to refresh when sync finishes
    if (wasRunning && !value) {
      document.dispatchEvent(new CustomEvent('bragbook-sync-completed'));
    } else if (!wasRunning && value) {
      document.dispatchEvent(new CustomEvent('bragbook-sync-started'));
    }
  }

  /**
   * Initialize event handlers
   */
  init() {
    // Check file status on load
    this.checkFileStatus();

    // Bind event handlers
    if (this.stage1Btn) {
      this.stage1Btn.addEventListener('click', () => this.executeStage1());
    }
    if (this.stage2Btn) {
      this.stage2Btn.addEventListener('click', () => this.executeStage2());
    }
    if (this.stage3Btn) {
      this.stage3Btn.addEventListener('click', () => this.executeStage3());
    }
    if (this.stage4Btn) {
      this.stage4Btn.addEventListener('click', async () => {
        await this.executeStage4();
        await this.checkFileStatus();
        setTimeout(() => this.fadeOut(this.stageProgress), 2500);
      });
    }
    if (this.fullSyncBtn) {
      this.fullSyncBtn.addEventListener('click', () => this.executeFullSync());
    }
    if (this.stopSyncBtn) {
      this.stopSyncBtn.addEventListener('click', () => this.stopSync());
    }
    if (this.deleteSyncDataBtn) {
      this.deleteSyncDataBtn.addEventListener('click', () => this.deleteSyncData());
    }
    if (this.deleteManifestBtn) {
      this.deleteManifestBtn.addEventListener('click', () => this.deleteManifest());
    }
    if (this.clearStage3StatusBtn) {
      this.clearStage3StatusBtn.addEventListener('click', () => this.clearStage3Status());
    }
    if (this.deleteOrphansBtn) {
      this.deleteOrphansBtn.addEventListener('click', () => this.deleteOrphans());
    }
    if (this.skipOrphansBtn) {
      this.skipOrphansBtn.addEventListener('click', () => this.hideOrphanPanel());
    }

    // Auto-refresh file status every 30 seconds
    setInterval(() => {
      if (!this.isRunning) {
        this.checkFileStatus(true); // Silent check
      }
    }, 30000);
  }

  /**
   * Check file status
   */
  async checkFileStatus(silent = false) {
    try {
      const response = await this.makeAjaxRequest('brag_book_sync_check_files');
      if (response.success) {
        const data = response.data;

        // SVG icons
        const checkIcon = '<svg xmlns="http://www.w3.org/2000/svg" height="20px" viewBox="0 -960 960 960" width="20px" fill="#46b450"><path d="m424-296 282-282-56-56-226 226-114-114-56 56 170 170Zm56 216q-83 0-156-31.5T197-197q-54-54-85.5-127T80-480q0-83 31.5-156T197-763q54-54 127-85.5T480-880q83 0 156 31.5T763-763q54 54 85.5 127T880-480q0 83-31.5 156T763-197q-54 54-127 85.5T480-80Z"/></svg>';
        const cancelIcon = '<svg xmlns="http://www.w3.org/2000/svg" height="20px" viewBox="0 -960 960 960" width="20px" fill="#ccc"><path d="m336-280 144-144 144 144 56-56-144-144 144-144-56-56-144 144-144-144-56 56 144 144-144 144 56 56ZM480-80q-83 0-156-31.5T197-197q-54-54-85.5-127T80-480q0-83 31.5-156T197-763q54-54 127-85.5T480-880q83 0 156 31.5T763-763q54 54 85.5 127T880-480q0 83-31.5 156T763-197q-54 54-127 85.5T480-80Z"/></svg>';

        // Update sync data status
        if (data.sync_data.exists) {
          const statusIcon = this.syncDataStatus?.querySelector('.status-icon');
          if (statusIcon) statusIcon.innerHTML = checkIcon;
          if (this.syncDataDate) this.syncDataDate.textContent = `(${data.sync_data.date})`;

          // Show link to JSON file if URL is provided
          const syncDataLink = document.getElementById('sync-data-link');
          if (syncDataLink) {
            if (data.sync_data.url) {
              syncDataLink.href = data.sync_data.url;
              syncDataLink.style.display = 'inline';
            } else {
              syncDataLink.style.display = 'none';
            }
          }

          // Display Stage 1 status if available
          if (data.stage1_info) {
            this.displayStage1Status(data.stage1_info);
          } else if (this.stage1Status) {
            // Show basic status if sync data exists but no detailed info
            this.stage1StatusContent.innerHTML = '<div>Sync data file exists</div>';
            this.stage1Status.style.display = 'block';
          }
        } else {
          const statusIcon = this.syncDataStatus?.querySelector('.status-icon');
          if (statusIcon) statusIcon.innerHTML = cancelIcon;
          if (this.syncDataDate) this.syncDataDate.textContent = '';
          const syncDataLink = document.getElementById('sync-data-link');
          if (syncDataLink) syncDataLink.style.display = 'none';
          // Hide Stage 1 status when sync data doesn't exist
          if (this.stage1Status) this.stage1Status.style.display = 'none';
        }

        // Update manifest status
        if (data.manifest.exists) {
          const statusIcon = this.manifestStatus?.querySelector('.status-icon');
          if (statusIcon) statusIcon.innerHTML = checkIcon;
          if (this.manifestDate) this.manifestDate.textContent = `(${data.manifest.date})`;

          // Show link to JSON file if URL is provided
          const manifestLink = document.getElementById('manifest-link');
          if (manifestLink) {
            if (data.manifest.url) {
              manifestLink.href = data.manifest.url;
              manifestLink.style.display = 'inline';
            } else {
              manifestLink.style.display = 'none';
            }
          }

          // Load manifest preview
          this.loadManifestPreview();
        } else {
          const statusIcon = this.manifestStatus?.querySelector('.status-icon');
          if (statusIcon) statusIcon.innerHTML = cancelIcon;
          if (this.manifestDate) this.manifestDate.textContent = '';
          const manifestLink = document.getElementById('manifest-link');
          if (manifestLink) manifestLink.style.display = 'none';
          if (this.manifestPreview) this.manifestPreview.style.display = 'none';
        }

        // Load Stage 3 status if available
        if (data.stage3_status && data.stage3_status.completed_at) {
          this.displayStage3Status(data.stage3_status);
        } else {
          if (this.stage3Status) this.stage3Status.style.display = 'none';
        }

        // Update button states
        this.updateButtonStates(data);
      }
    } catch (error) {
      if (!silent) {
        console.error('Failed to check file status:', error);
      }
    }
  }

  /**
   * Update button states based on file status
   */
  updateButtonStates(fileStatus) {
    // Reset all button styles first
    if (this.stage1Btn) {
      this.stage1Btn.classList.remove('button-primary');
      this.stage1Btn.classList.add('button');
    }
    if (this.stage2Btn) {
      this.stage2Btn.classList.remove('button-primary');
      this.stage2Btn.classList.add('button');
    }
    if (this.stage3Btn) {
      this.stage3Btn.classList.remove('button-primary');
      this.stage3Btn.classList.add('button');
    }
    if (this.stage4Btn) {
      this.stage4Btn.classList.remove('button-primary');
      this.stage4Btn.classList.add('button');
    }

    // Determine which stage should be active (black)
    if (!fileStatus.sync_data.exists) {
      // Stage 1 should be active (black)
      if (this.stage1Btn) {
        this.stage1Btn.classList.remove('button');
        this.stage1Btn.classList.add('button-primary');
      }
      // Stage 2 is disabled
      if (this.stage2Btn) {
        this.stage2Btn.disabled = true;
        this.stage2Btn.title = 'Stage 1 must be completed first';
      }
      // Stage 3 is disabled
      if (this.stage3Btn) {
        this.stage3Btn.disabled = true;
        this.stage3Btn.title = 'Stage 1 and Stage 2 must be completed first';
      }
    } else if (!fileStatus.manifest.exists) {
      // Stage 2 should be active (black) since sync data exists
      if (this.stage2Btn) {
        this.stage2Btn.classList.remove('button');
        this.stage2Btn.classList.add('button-primary');
        this.stage2Btn.disabled = false;
        this.stage2Btn.title = 'Build case ID manifest';
      }
      // Stage 3 is disabled
      if (this.stage3Btn) {
        this.stage3Btn.disabled = true;
        this.stage3Btn.title = 'Stage 2 must be completed first';
      }
    } else {
      // Both sync data and manifest exist
      if (this.stage2Btn) {
        this.stage2Btn.disabled = false;
        this.stage2Btn.title = 'Build case ID manifest';
      }
      if (this.stage3Btn) {
        this.stage3Btn.disabled = false;
        this.stage3Btn.title = 'Process cases from manifest';
      }
      if (this.stage4Btn) {
        // Providers & Practices enabled: Stage 4 is the final/current stage.
        this.stage4Btn.classList.remove('button');
        this.stage4Btn.classList.add('button-primary');
        this.stage4Btn.disabled = false;
        this.stage4Btn.title = 'Look up and create provider practices';
      } else if (this.stage3Btn) {
        // No Stage 4: Stage 3 is the final/current stage.
        this.stage3Btn.classList.remove('button');
        this.stage3Btn.classList.add('button-primary');
      }
    }
  }

  /**
   * Execute Stage 1
   */
  async executeStage1() {
    if (this.isRunning) return;

    // Show confirmation dialog
    _modules_sync_dialog_js__WEBPACK_IMPORTED_MODULE_0__.syncDialog.showConfirm('Execute Stage 1', 'Fetch sidebar data and process procedures?', {
      confirmText: 'Execute',
      cancelText: 'Cancel',
      confirmButtonClass: 'button-primary',
      onConfirm: () => this.executeStage1Confirmed()
    });
  }

  /**
   * Execute Stage 1 after confirmation
   */
  async executeStage1Confirmed() {
    this.isRunning = true;
    if (this.stage1Btn) this.stage1Btn.disabled = true;

    // Clear previous status panels (stages overwrite their own files)
    this.cleanPreviousSyncData();
    this.showProgress('Stage 1: Fetching terms data...');
    try {
      const response = await this.makeAjaxRequest('brag_book_sync_stage_1');
      if (response.success) {
        const data = response.data;
        this.showProgress('Stage 1 completed', 100);

        // Display Stage 1 status
        this.displayStage1Status(data);

        // Show success message
        this.showNotice('success', `Stage 1 completed: ${data.procedures_created} procedures created, ${data.procedures_updated} updated`);

        // Refresh file status
        await this.checkFileStatus();

        // Hide progress after 2 seconds
        setTimeout(() => {
          this.fadeOut(this.stageProgress);
        }, 2000);
      } else {
        throw new Error(response.data?.message || 'Stage 1 failed');
      }
    } catch (error) {
      console.error('Stage 1 error:', error);
      this.showNotice('error', `Stage 1 failed: ${error.message}`);
      if (this.stageProgress) this.stageProgress.style.display = 'none';
    } finally {
      this.isRunning = false;
      if (this.stage1Btn) this.stage1Btn.disabled = false;
    }
  }

  /**
   * Execute Stage 2
   */
  async executeStage2() {
    if (this.isRunning) return;

    // Show confirmation dialog
    _modules_sync_dialog_js__WEBPACK_IMPORTED_MODULE_0__.syncDialog.showConfirm('Execute Stage 2', 'Build case ID manifest? This may take several minutes.', {
      confirmText: 'Execute',
      cancelText: 'Cancel',
      confirmButtonClass: 'button-primary',
      onConfirm: () => this.executeStage2Confirmed()
    });
  }

  /**
   * Execute Stage 2 after confirmation
   */
  async executeStage2Confirmed() {
    this.isRunning = true;
    if (this.stage2Btn) this.stage2Btn.disabled = true;
    this.showProgress('Stage 2: Starting manifest creation...');

    // Start progress polling
    const progressInterval = setInterval(async () => {
      try {
        const progressResponse = await this.makeAjaxRequest('brag_book_sync_get_progress');
        if (progressResponse.success && progressResponse.data.active) {
          const progress = progressResponse.data;
          const percentage = progress.percentage || 0;
          const message = progress.message || 'Processing...';
          this.showProgress(`Stage 2: ${message}`, percentage);
        }
      } catch (error) {
        console.error('Progress polling error:', error);
      }
    }, 2000); // Poll every 2 seconds

    try {
      // Start the sync with a longer timeout
      const response = await this.makeAjaxRequest('brag_book_sync_stage_2', {
        tablet: this.tabletToggle?.checked ? '1' : '0'
      }, 300000); // 5 minute timeout

      // Stop progress polling
      clearInterval(progressInterval);
      if (response.success) {
        const data = response.data;
        this.showProgress('Stage 2 completed', 100);

        // Show success message
        const message = data.file_exists ? `Manifest already exists: ${data.procedure_count} procedures, ${data.case_count} cases` : `Stage 2 completed: ${data.procedure_count} procedures, ${data.case_count} cases mapped`;
        this.showNotice('success', message);

        // Refresh file status
        await this.checkFileStatus();

        // Hide progress after 2 seconds
        setTimeout(() => {
          this.fadeOut(this.stageProgress);
        }, 2000);
      } else {
        throw new Error(response.data?.message || 'Stage 2 failed');
      }
    } catch (error) {
      // Stop progress polling
      clearInterval(progressInterval);
      console.error('Stage 2 error:', error);
      this.showNotice('error', `Stage 2 failed: ${error.message}`);
      if (this.stageProgress) this.stageProgress.style.display = 'none';
    } finally {
      this.isRunning = false;
      if (this.stage2Btn) this.stage2Btn.disabled = false;
    }
  }

  /**
   * Execute Stage 3
   */
  async executeStage3() {
    if (this.isRunning) return;

    // Show confirmation dialog
    _modules_sync_dialog_js__WEBPACK_IMPORTED_MODULE_0__.syncDialog.showConfirm('Execute Stage 3', 'Process cases from manifest? This will process cases in batches.', {
      confirmText: 'Execute',
      cancelText: 'Cancel',
      confirmButtonClass: 'button-primary',
      onConfirm: () => this.executeStage3Confirmed()
    });
  }

  /**
   * Execute Stage 3 after confirmation
   */
  async executeStage3Confirmed() {
    if (false) // removed by dead control flow
{}
    this.isRunning = true;
    if (this.stage3Btn) this.stage3Btn.disabled = true;
    this.showProgress('Stage 3: Starting case processing...');

    // Start progress polling
    const progressInterval = setInterval(async () => {
      try {
        const progressResponse = await this.makeAjaxRequest('brag_book_sync_get_progress');
        if (progressResponse.success && progressResponse.data.active) {
          const progress = progressResponse.data;
          const percentage = progress.percentage || 0;
          const message = progress.message || 'Processing...';
          this.showProgress(`Stage 3: ${message}`, percentage);
        }
      } catch (error) {
        console.error('Progress polling error:', error);
      }
    }, 2000); // Poll every 2 seconds

    try {
      // Process Stage 3 in batches
      await this.processStage3Batches(progressInterval);

      // Stop progress polling
      clearInterval(progressInterval);
    } catch (error) {
      // Stop progress polling
      clearInterval(progressInterval);
      console.error('Stage 3 error:', error);
      this.showNotice('error', `Stage 3 failed: ${error.message}`);
      if (this.stageProgress) this.stageProgress.style.display = 'none';
    } finally {
      this.isRunning = false;
      if (this.stage3Btn) this.stage3Btn.disabled = false;
      // Refresh button states
      await this.checkFileStatus();
    }
  }

  /**
   * Process Stage 3 in batches with automatic resumption
   */
  async processStage3Batches(progressInterval) {
    let needsContinue = true;
    let totalProcessed = 0;
    let totalCreated = 0;
    let totalUpdated = 0;
    let totalFailed = 0;
    let totalCases = 0;
    let lastProcessed = -1;
    let stuckCount = 0;
    while (needsContinue) {
      // Process a batch (3 minute timeout per batch)
      const response = await this.makeAjaxRequest('brag_book_sync_stage_3', {}, 180000);
      if (!response.success) {
        throw new Error(response.data?.message || response.data?.error || 'Stage 3 batch failed');
      }
      const data = response.data;
      totalProcessed = data.processed_cases || 0;
      totalCreated = data.created_posts || 0;
      totalUpdated = data.updated_posts || 0;
      totalFailed = data.failed_cases || 0;
      totalCases = data.total_cases || 0;
      needsContinue = data.needs_continue || false;

      // Detect infinite loop - if no progress after 3 attempts, stop
      if (totalProcessed === lastProcessed) {
        stuckCount++;
        console.warn(`Stage 3: No progress detected (attempt ${stuckCount}/3)`);
        if (stuckCount >= 3) {
          this.showNotice('warning', `Processing stopped at ${totalProcessed}/${totalCases} cases - no further progress possible`);
          needsContinue = false;
          break;
        }
      } else {
        stuckCount = 0;
      }
      lastProcessed = totalProcessed;

      // Update progress
      const progress = data.progress || totalProcessed / totalCases * 100;
      this.showProgress(`Stage 3: Processing cases... ${totalProcessed}/${totalCases}`, progress);

      // Brief pause between batches
      if (needsContinue) {
        await new Promise(resolve => setTimeout(resolve, 1500));
      }
    }

    // All batches complete
    const message = `Stage 3 completed: ${totalCreated} created, ${totalUpdated} updated${totalFailed > 0 ? `, ${totalFailed} failed` : ''} (${totalProcessed}/${totalCases} processed)`;

    // Refresh file status to show Stage 3 status
    await this.checkFileStatus();

    // Auto-detect orphans after Stage 3 completes
    await this.detectOrphans();

    // Stage 4: look up each provider's practices and create them.
    // Runs as a visible step before Stage 3 is marked complete.
    if (this.stage4Btn) {
      await this.executeStage4();
    } else {
      this.showProgress('Stage 3 completed', 100);
    }
    this.showNotice('success', message);

    // Hide progress after 2 seconds
    setTimeout(() => {
      this.fadeOut(this.stageProgress);
    }, 2000);
  }

  /**
   * Execute Stage 4: look up each provider's practices and create them.
   * Drives the progress bar so it is visible within Stage 3 / Full Sync.
   */
  async executeStage4() {
    this.showProgress('Stage 4: Looking up provider practices…', 95);
    const response = await this.makeAjaxRequest('brag_book_sync_stage_4', {}, 120000);
    if (response && response.success && response.data) {
      this.displayStage4Status(response.data);
      this.showProgress(response.data.message || 'Stage 4 completed', 100);
    } else {
      this.showProgress('Stage 4 failed', 100);
    }
    return response;
  }

  /**
   * Render the Stage 4 status panel with highlighted counts.
   */
  displayStage4Status(data) {
    if (!this.stage4Status || !this.stage4StatusContent) {
      return;
    }
    const providers = data.providers_created || 0;
    const practices = data.practices_created || 0;
    this.stage4StatusContent.innerHTML = '<div style="display:flex; gap:32px; align-items:center;">' + '<div><span style="font-size:24px; font-weight:700; color:#CC0000;">' + providers + '</span> ' + '<span style="font-weight:600;">Providers</span></div>' + '<div><span style="font-size:24px; font-weight:700; color:#CC0000;">' + practices + '</span> ' + '<span style="font-weight:600;">Practices</span></div>' + '</div>';
    this.stage4Status.style.display = 'block';
  }

  /**
   * Execute Full Sync (all stages — four when Providers & Practices are enabled,
   * otherwise three).
   */
  async executeFullSync() {
    if (this.isRunning) return;

    // Stage 4 (Providers & Practices) only renders its button when enabled,
    // so its presence tells us whether this is a three- or four-stage run.
    const totalStages = this.stage4Btn ? 4 : 3;

    // Show confirmation dialog
    _modules_sync_dialog_js__WEBPACK_IMPORTED_MODULE_0__.syncDialog.showConfirm('Execute Full Sync', `This will run all ${totalStages} stages sequentially and may take a considerable amount of time. Continue?`, {
      confirmText: 'Execute',
      cancelText: 'Cancel',
      confirmButtonClass: 'button-primary',
      onConfirm: () => this.executeFullSyncConfirmed()
    });
  }

  /**
   * Execute Full Sync after confirmation
   */
  async executeFullSyncConfirmed() {
    this.isRunning = true;
    this.shouldStop = false;
    this.setAllButtonsDisabled(true);
    this.showStopButton(true);

    // Start elapsed timer
    this.syncStartTime = Date.now();
    this.syncTimerInterval = setInterval(() => {
      const elapsed = Math.floor((Date.now() - this.syncStartTime) / 1000);
      const mins = Math.floor(elapsed / 60);
      const secs = elapsed % 60;
      if (this.stageProgressTimer) {
        this.stageProgressTimer.textContent = mins > 0 ? `${mins}m ${secs}s` : `${secs}s`;
      }
    }, 1000);
    try {
      // Clear previous status panels immediately
      this.cleanPreviousSyncData();

      // Stage 1
      this.showProgress('Stage 1: Fetching procedures...', 0);
      // Yield to the browser so the progress bar renders before the network request starts.
      await new Promise(resolve => requestAnimationFrame(resolve));
      const stage1Response = await this.makeAjaxRequest('brag_book_sync_stage_1');
      if (!stage1Response.success) {
        throw new Error(stage1Response.data?.message || 'Stage 1 failed');
      }
      this.showProgress('Stage 1 complete — building manifest...', 33);
      this.displayStage1Status(stage1Response.data);
      if (this.shouldStop) throw new Error('Sync stopped by user');

      // Stage 2
      this.currentProgressInterval = setInterval(async () => {
        try {
          const progressResponse = await this.makeAjaxRequest('brag_book_sync_get_progress');
          if (progressResponse.success && progressResponse.data.active) {
            const pct = 33 + (progressResponse.data.percentage || 0) * 0.33;
            this.showProgress(`Stage 2: ${progressResponse.data.message || 'Building manifest...'}`, pct);
          }
        } catch (_) {}
      }, 2000);
      const stage2Response = await this.makeAjaxRequest('brag_book_sync_stage_2', {
        tablet: this.tabletToggle?.checked ? '1' : '0'
      }, 300000);
      clearInterval(this.currentProgressInterval);
      this.currentProgressInterval = null;
      if (!stage2Response.success) {
        throw new Error(stage2Response.data?.message || 'Stage 2 failed');
      }
      this.showProgress('Stage 2 complete — processing cases...', 66);
      await this.loadManifestPreview();
      if (this.shouldStop) throw new Error('Sync stopped by user');

      // Stage 3 (batch loop)
      let needsContinue = true;
      let created = 0;
      let updated = 0;
      let failed = 0;
      let processed = 0;
      let total = 0;
      let lastProcessed = -1;
      let stuckCount = 0;

      // Poll stage progress every 2s so the user sees per-case feedback
      // within each batch (same transient mechanism used by stage 2).
      this.currentProgressInterval = setInterval(async () => {
        try {
          const p = await this.makeAjaxRequest('brag_book_sync_get_progress');
          if (p.success && p.data?.active && p.data.total > 0) {
            const pct = 66 + p.data.current / p.data.total * 34;
            this.showProgress(`Stage 3: ${p.data.current}/${p.data.total} cases`, pct);
          }
        } catch (_) {}
      }, 2000);
      while (needsContinue) {
        if (this.shouldStop) throw new Error('Sync stopped by user');
        const stage3Response = await this.makeAjaxRequest('brag_book_sync_stage_3', {}, 180000);
        if (!stage3Response.success) {
          throw new Error(stage3Response.data?.message || stage3Response.data?.error || 'Stage 3 failed');
        }
        const d = stage3Response.data;
        created = d.created_posts || 0;
        updated = d.updated_posts || 0;
        failed = d.failed_cases || 0;
        processed = d.processed_cases || 0;
        total = d.total_cases || 0;
        needsContinue = d.needs_continue || false;
        if (processed === lastProcessed) {
          stuckCount++;
          if (stuckCount >= 3) {
            this.showNotice('warning', `Stage 3 stopped at ${processed}/${total} cases — no further progress`);
            needsContinue = false;
            break;
          }
        } else {
          stuckCount = 0;
        }
        lastProcessed = processed;
        const pct = 66 + (total > 0 ? processed / total : 1) * 34;
        this.showProgress(`Stage 3: ${processed}/${total} cases`, pct);
        if (needsContinue) {
          await new Promise(resolve => setTimeout(resolve, 1500));
        }
      }
      clearInterval(this.currentProgressInterval);
      this.currentProgressInterval = null;

      // Show final Stage 3 results
      this.displayStage3Status({
        completed_at: new Date().toLocaleString(),
        created_posts: created,
        updated_posts: updated,
        failed_cases: failed,
        processed_cases: processed,
        total_cases: total
      });
      await this.checkFileStatus();
      await this.detectOrphans();

      // Stage 4: look up each provider's practices and create them.
      // Runs as a visible step before the sync is marked complete.
      if (this.stage4Btn) {
        await this.executeStage4();
      }
      this.showProgress('Full Sync completed', 100);
      const finalMessage = `Full Sync complete — ${created} created, ${updated} updated${failed > 0 ? `, ${failed} failed` : ''} (${processed}/${total} cases)`;
      this.showNotice('success', finalMessage);
      setTimeout(() => this.fadeOut(this.stageProgress), 3000);
    } catch (error) {
      if (this.currentProgressInterval) {
        clearInterval(this.currentProgressInterval);
        this.currentProgressInterval = null;
      }
      if (this.shouldStop) {
        this.showNotice('warning', 'Full Sync stopped by user');
        this.showProgress('Sync stopped', 0);
      } else {
        this.showNotice('error', `Full Sync failed: ${error.message}`);
      }
      setTimeout(() => {
        if (this.stageProgress) this.stageProgress.style.display = 'none';
      }, 3000);
    } finally {
      clearInterval(this.syncTimerInterval);
      this.syncTimerInterval = null;
      this.syncStartTime = null;
      if (this.stageProgressTimer) this.stageProgressTimer.textContent = '';
      this.isRunning = false;
      this.shouldStop = false;
      this.setAllButtonsDisabled(false);
      this.showStopButton(false);
      await this.checkFileStatus();
    }
  }

  /**
   * Clean previous sync data UI — sync stages overwrite their own files,
   * so pre-deletion is unnecessary and only added latency before Stage 1.
   */
  cleanPreviousSyncData() {
    if (this.stage1Status) this.stage1Status.style.display = 'none';
    if (this.stage3Status) this.stage3Status.style.display = 'none';
    if (this.manifestPreview) this.manifestPreview.style.display = 'none';
    if (this.orphanPanel) this.orphanPanel.style.display = 'none';
  }

  /**
   * Stop sync process
   */
  stopSync() {
    if (!this.isRunning) return;
    _modules_sync_dialog_js__WEBPACK_IMPORTED_MODULE_0__.syncDialog.showConfirm('Stop Sync', 'Are you sure you want to stop the sync process?', {
      confirmText: 'Stop',
      cancelText: 'Cancel',
      confirmButtonClass: 'button-danger',
      onConfirm: () => {
        this.shouldStop = true;
        this.showNotice('info', 'Stopping sync process...');

        // Clear any active progress interval
        if (this.currentProgressInterval) {
          clearInterval(this.currentProgressInterval);
          this.currentProgressInterval = null;
        }
      }
    });
  }

  /**
   * Show/hide stop button
   */
  showStopButton(show) {
    if (this.stopSyncBtn) {
      this.stopSyncBtn.style.display = show ? 'inline-flex' : 'none';
    }
  }

  /**
   * Set all buttons disabled state
   */
  setAllButtonsDisabled(disabled) {
    if (this.stage1Btn) this.stage1Btn.disabled = disabled;
    if (this.stage2Btn) this.stage2Btn.disabled = disabled;
    if (this.stage3Btn) this.stage3Btn.disabled = disabled;
    if (this.fullSyncBtn) this.fullSyncBtn.disabled = disabled;
  }

  /**
   * Delete sync data file
   */
  async deleteSyncData() {
    if (this.isRunning) {
      this.showNotice('error', 'Cannot delete files while sync is running');
      return;
    }
    _modules_sync_dialog_js__WEBPACK_IMPORTED_MODULE_0__.syncDialog.showConfirm('Delete Sync Data', 'Are you sure you want to delete the sync data file? This will require running Stage 1 again.', {
      confirmText: 'Delete',
      cancelText: 'Cancel',
      confirmButtonClass: 'button-danger',
      onConfirm: () => this.deleteSyncDataConfirmed()
    });
  }

  /**
   * Delete sync data file (confirmed)
   */
  async deleteSyncDataConfirmed() {
    try {
      const response = await this.makeAjaxRequest('brag_book_sync_delete_file', {
        file: 'sync_data'
      });
      if (response.success) {
        this.showNotice('success', 'Sync data file deleted successfully');
        await this.checkFileStatus();
      } else {
        this.showNotice('error', response.data?.message || 'Failed to delete sync data file');
      }
    } catch (error) {
      this.showNotice('error', `Error deleting sync data: ${error.message}`);
    }
  }

  /**
   * Delete manifest file
   */
  async deleteManifest() {
    if (this.isRunning) {
      this.showNotice('error', 'Cannot delete files while sync is running');
      return;
    }
    _modules_sync_dialog_js__WEBPACK_IMPORTED_MODULE_0__.syncDialog.showConfirm('Delete Manifest', 'Are you sure you want to delete the manifest file? This will require running Stage 2 again.', {
      confirmText: 'Delete',
      cancelText: 'Cancel',
      confirmButtonClass: 'button-danger',
      onConfirm: () => this.deleteManifestConfirmed()
    });
  }

  /**
   * Delete manifest file (confirmed)
   */
  async deleteManifestConfirmed() {
    try {
      const response = await this.makeAjaxRequest('brag_book_sync_delete_file', {
        file: 'manifest'
      });
      if (response.success) {
        this.showNotice('success', 'Manifest file deleted successfully');
        await this.checkFileStatus();
      } else {
        this.showNotice('error', response.data?.message || 'Failed to delete manifest file');
      }
    } catch (error) {
      this.showNotice('error', `Error deleting manifest: ${error.message}`);
    }
  }

  /**
   * Load manifest summary
   */
  async loadManifestPreview() {
    try {
      const response = await this.makeAjaxRequest('brag_book_sync_get_manifest_preview');
      if (response.success && response.data.exists) {
        const data = response.data;
        const html = `<div>` + `<strong>Procedures:</strong> ${data.total_procedures} &nbsp; ` + `<strong>Cases:</strong> ${data.total_cases} &nbsp; ` + `<strong>Built:</strong> ${data.date}` + `</div>`;
        if (this.manifestPreviewContent) this.manifestPreviewContent.innerHTML = html;
        if (this.manifestPreview) this.manifestPreview.style.display = 'block';
      }
    } catch (error) {
      console.error('Failed to load manifest preview:', error);
    }
  }

  /**
   * Display Stage 1 status
   */
  displayStage1Status(data) {
    if (!data || !this.stage1Status || !this.stage1StatusContent) {
      if (this.stage1Status) this.stage1Status.style.display = 'none';
      return;
    }
    let html = `<div style="margin-bottom: 10px;">`;
    html += `<strong>Sync data file created successfully</strong><br>`;
    html += `</div>`;
    html += `<div style="border-top: 1px solid #ddd; padding-top: 10px;">`;
    html += `<strong>Results:</strong><br>`;
    html += `<div style="margin: 5px 0;">`;
    html += `Created: ${data.procedures_created || 0} procedures<br>`;
    html += `Updated: ${data.procedures_updated || 0} procedures<br>`;
    html += `Total: ${data.total_procedures || data.procedures_created + data.procedures_updated || 0} procedures`;
    html += `</div>`;
    html += `</div>`;
    this.stage1StatusContent.innerHTML = html;
    this.stage1Status.style.display = 'block';
  }

  /**
   * Display Stage 3 status
   */
  displayStage3Status(status) {
    if (!status || !this.stage3Status || !this.stage3StatusContent) {
      if (this.stage3Status) this.stage3Status.style.display = 'none';
      return;
    }
    let html = `<div style="margin-bottom: 10px;">`;
    html += `<strong>Last Run:</strong> ${status.completed_at}<br>`;
    if (status.completed_at_human) {
      html += `<span style="color: #666; font-size: 12px;">(${status.completed_at_human})</span><br>`;
    }
    html += `</div>`;
    html += `<div style="border-top: 1px solid #ddd; padding-top: 10px;">`;
    html += `<strong>Results:</strong><br>`;
    html += `<div style="margin: 5px 0;">`;
    html += `Created: ${status.created_posts || 0} cases<br>`;
    html += `Updated: ${status.updated_posts || 0} cases<br>`;
    if (status.failed_cases > 0) {
      html += `Failed: ${status.failed_cases} cases<br>`;
    }
    html += `Total Processed: ${status.processed_cases || 0} / ${status.total_cases || 0} cases`;
    html += `</div>`;
    html += `</div>`;

    // Add clear button
    html += `<button type="button" id="clear-stage3-status-btn" class="button button-danger-outline button-small" title="Clear Stage 3 status">`;
    html += `<svg xmlns="http://www.w3.org/2000/svg" height="14px" viewBox="0 -960 960 960" width="14px" fill="currentColor"><path d="m336-293.85 144-144 144 144L666.15-336l-144-144 144-144L624-666.15l-144 144-144-144L293.85-624l144 144-144 144L336-293.85ZM480.07-100q-78.84 0-148.21-29.92t-120.68-81.21q-51.31-51.29-81.25-120.63Q100-401.1 100-479.93q0-78.84 29.92-148.21t81.21-120.68q51.29-51.31 120.63-81.25Q401.1-860 479.93-860q78.84 0 148.21 29.92t120.68 81.21q51.31 51.29 81.25 120.63Q860-558.9 860-480.07q0 78.84-29.92 148.21t-81.21 120.68q-51.29 51.31-120.63 81.25Q558.9-100 480.07-100Z"/></svg>`;
    html += `Clear Status`;
    html += `</button>`;
    this.stage3StatusContent.innerHTML = html;
    this.stage3Status.style.display = 'block';

    // Re-bind the clear button event after adding it to the DOM
    const clearBtn = document.getElementById('clear-stage3-status-btn');
    if (clearBtn) {
      clearBtn.addEventListener('click', () => this.clearStage3Status());
    }
  }

  /**
   * Clear Stage 3 status
   */
  async clearStage3Status() {
    _modules_sync_dialog_js__WEBPACK_IMPORTED_MODULE_0__.syncDialog.showConfirm('Clear Stage 3 Status', 'Are you sure you want to clear the Stage 3 status? This will not delete the synced posts.', {
      confirmText: 'Clear',
      cancelText: 'Cancel',
      confirmButtonClass: 'button-danger',
      onConfirm: () => this.clearStage3StatusConfirmed()
    });
  }

  /**
   * Clear Stage 3 status (confirmed)
   */
  async clearStage3StatusConfirmed() {
    try {
      const response = await this.makeAjaxRequest('brag_book_sync_clear_stage3_status');
      if (response.success) {
        this.showNotice('success', 'Stage 3 status cleared successfully');
        // Hide the status box
        if (this.stage3Status) this.stage3Status.style.display = 'none';
      } else {
        this.showNotice('error', response.data?.message || 'Failed to clear Stage 3 status');
      }
    } catch (error) {
      this.showNotice('error', `Error clearing Stage 3 status: ${error.message}`);
    }
  }

  /**
   * Detect orphaned items after sync completion
   */
  async detectOrphans() {
    if (!this.orphanPanel) return;

    // Show the panel with loading state
    this.orphanPanel.style.display = 'block';
    if (this.orphanContent) {
      this.orphanContent.textContent = '';
      const loadingP = document.createElement('p');
      loadingP.className = 'description';
      loadingP.textContent = 'Scanning for orphaned items...';
      this.orphanContent.appendChild(loadingP);
    }
    if (this.orphanActions) this.orphanActions.style.display = 'none';
    if (this.orphanResult) this.orphanResult.style.display = 'none';
    try {
      const response = await this.makeAjaxRequest('brag_book_sync_detect_orphans');
      if (!response.success) {
        this.setOrphanContentText(response.data?.message || 'Detection failed', '#d63638');
        return;
      }
      const data = response.data;
      const deleted = data.deleted || 0;
      if (deleted === 0 && (!data.report || data.report.total === 0)) {
        this.showNoOrphans();
        return;
      }

      // Orphans were auto-deleted — show what was removed and why
      this.showOrphanDeletionSummary(data);
    } catch (error) {
      console.error('Orphan detection error:', error);
      this.setOrphanContentText('Error detecting orphans: ' + error.message, '#d63638');
    }
  }

  /**
   * Helper to set orphan content with plain text
   */
  setOrphanContentText(text, color = '') {
    if (!this.orphanContent) return;
    this.orphanContent.textContent = '';
    const p = document.createElement('p');
    p.className = 'description';
    if (color) p.style.color = color;
    p.textContent = text;
    this.orphanContent.appendChild(p);
  }

  /**
   * Show orphan preview grouped by type using safe DOM methods
   */
  showOrphanPreview(report) {
    if (!this.orphanContent) return;
    this.orphanContent.textContent = '';
    const heading = document.createElement('p');
    const strong = document.createElement('strong');
    strong.textContent = `Found ${report.total} orphaned item${report.total !== 1 ? 's' : ''}:`;
    heading.appendChild(strong);
    this.orphanContent.appendChild(heading);
    const list = document.createElement('ul');
    list.style.cssText = 'margin: 8px 0; padding-left: 20px;';
    for (const [type, data] of Object.entries(report.by_type)) {
      if (data.count > 0) {
        const typeLabel = type.charAt(0).toUpperCase() + type.slice(1) + 's';
        const li = document.createElement('li');
        const liStrong = document.createElement('strong');
        liStrong.textContent = `${data.count} ${typeLabel}`;
        li.appendChild(liStrong);
        if (data.items && data.items.length > 0) {
          const subList = document.createElement('ul');
          subList.style.cssText = 'margin: 4px 0; padding-left: 16px; font-size: 12px; color: #646970;';
          const displayItems = data.items.slice(0, 5);
          for (const item of displayItems) {
            const subLi = document.createElement('li');
            subLi.textContent = `${item.name} (API: ${item.api_id}, WP: ${item.wordpress_id})`;
            subList.appendChild(subLi);
          }
          if (data.items.length > 5) {
            const moreLi = document.createElement('li');
            moreLi.textContent = `... and ${data.items.length - 5} more`;
            subList.appendChild(moreLi);
          }
          li.appendChild(subList);
        }
        list.appendChild(li);
      }
    }
    this.orphanContent.appendChild(list);
    const warning = document.createElement('p');
    warning.className = 'description';
    warning.style.color = '#d63638';
    warning.textContent = 'These items no longer exist in the API and should be removed for HIPAA compliance.';
    this.orphanContent.appendChild(warning);
    if (this.orphanActions) this.orphanActions.style.display = 'block';
  }

  /**
   * Show "no orphans found" message
   */
  showNoOrphans() {
    this.setOrphanContentText('No orphaned items found. All synced items are up to date.', '#00a32a');
    if (this.orphanActions) this.orphanActions.style.display = 'none';

    // Auto-hide after 5 seconds
    setTimeout(() => {
      this.hideOrphanPanel();
    }, 5000);
  }

  /**
   * Show summary of auto-deleted orphans
   */
  showOrphanDeletionSummary(data) {
    if (!this.orphanContent) return;
    this.orphanContent.textContent = '';

    // Success heading
    const heading = document.createElement('p');
    heading.style.color = '#00a32a';
    const headingStrong = document.createElement('strong');
    headingStrong.textContent = data.message || `${data.deleted} orphaned item${data.deleted !== 1 ? 's' : ''} removed`;
    heading.appendChild(headingStrong);
    this.orphanContent.appendChild(heading);

    // Deletion reasons list
    if (data.reasons && data.reasons.length > 0) {
      const list = document.createElement('ul');
      list.style.cssText = 'margin: 8px 0; padding-left: 20px; font-size: 12px; color: #646970;';
      for (const reason of data.reasons) {
        const li = document.createElement('li');
        li.textContent = reason;
        list.appendChild(li);
      }
      this.orphanContent.appendChild(list);
    }

    // Errors
    if (data.errors && data.errors.length > 0) {
      const errHeading = document.createElement('p');
      errHeading.style.cssText = 'color: #d63638; margin-top: 8px;';
      const errStrong = document.createElement('strong');
      errStrong.textContent = 'Errors:';
      errHeading.appendChild(errStrong);
      this.orphanContent.appendChild(errHeading);
      const errList = document.createElement('ul');
      errList.style.cssText = 'padding-left: 20px; font-size: 12px; color: #d63638;';
      for (const err of data.errors) {
        const li = document.createElement('li');
        li.textContent = err;
        errList.appendChild(li);
      }
      this.orphanContent.appendChild(errList);
    }
    if (this.orphanActions) this.orphanActions.style.display = 'none';

    // Auto-hide after 15 seconds
    setTimeout(() => {
      this.hideOrphanPanel();
    }, 15000);
  }

  /**
   * Delete detected orphans after user confirmation
   */
  async deleteOrphans() {
    if (!this.detectedOrphans || this.detectedOrphans.length === 0) {
      this.showNotice('warning', 'No orphans to delete');
      return;
    }
    const count = this.detectedOrphans.length;
    const confirmed = confirm(`Are you sure you want to delete ${count} orphaned item${count !== 1 ? 's' : ''}? This action cannot be undone.`);
    if (!confirmed) return;
    if (this.deleteOrphansBtn) this.deleteOrphansBtn.disabled = true;
    this.setOrphanContentText('Deleting orphaned items...');
    if (this.orphanActions) this.orphanActions.style.display = 'none';
    try {
      const response = await this.makeAjaxRequest('brag_book_sync_delete_orphans', {
        orphans: JSON.stringify(this.detectedOrphans)
      });
      if (response.success) {
        this.showOrphanDeletionResult(response.data);
      } else {
        this.setOrphanContentText('Deletion failed: ' + (response.data?.message || 'Unknown error'), '#d63638');
      }
    } catch (error) {
      console.error('Orphan deletion error:', error);
      this.setOrphanContentText('Error: ' + error.message, '#d63638');
    } finally {
      if (this.deleteOrphansBtn) this.deleteOrphansBtn.disabled = false;
      this.detectedOrphans = [];
    }
  }

  /**
   * Show orphan deletion result using safe DOM methods
   */
  showOrphanDeletionResult(data) {
    if (!this.orphanContent) return;
    this.orphanContent.textContent = '';
    const msgP = document.createElement('p');
    msgP.style.color = '#00a32a';
    const msgStrong = document.createElement('strong');
    msgStrong.textContent = data.message;
    msgP.appendChild(msgStrong);
    this.orphanContent.appendChild(msgP);
    if (data.items && data.items.length > 0) {
      const list = document.createElement('ul');
      list.style.cssText = 'margin: 8px 0; padding-left: 20px; font-size: 12px;';
      for (const item of data.items) {
        const li = document.createElement('li');
        li.textContent = `${item.item_type}: ${item.name} (WP ID: ${item.wordpress_id}) - deleted`;
        list.appendChild(li);
      }
      this.orphanContent.appendChild(list);
    }
    if (data.errors && data.errors.length > 0) {
      const errHeading = document.createElement('p');
      errHeading.style.cssText = 'color: #d63638; margin-top: 8px;';
      const errStrong = document.createElement('strong');
      errStrong.textContent = 'Errors:';
      errHeading.appendChild(errStrong);
      this.orphanContent.appendChild(errHeading);
      const errList = document.createElement('ul');
      errList.style.cssText = 'padding-left: 20px; font-size: 12px; color: #d63638;';
      for (const err of data.errors) {
        const li = document.createElement('li');
        li.textContent = err;
        errList.appendChild(li);
      }
      this.orphanContent.appendChild(errList);
    }
    if (this.orphanActions) this.orphanActions.style.display = 'none';

    // Auto-hide after 10 seconds
    setTimeout(() => {
      this.hideOrphanPanel();
    }, 10000);
  }

  /**
   * Hide the orphan detection panel
   */
  hideOrphanPanel() {
    if (this.orphanPanel) {
      this.fadeOut(this.orphanPanel);
    }
    this.detectedOrphans = [];
  }

  /**
   * Show progress
   */
  /**
   * Create the sync warning banner element
   */
  createSyncWarningBanner() {
    const banner = document.createElement('div');
    banner.id = 'sync-warning-banner';
    banner.style.cssText = 'display:none; background:#d63638; color:#fff; padding:12px 20px; font-size:14px; font-weight:600; text-align:center; border-radius:5px; margin-bottom:10px;';
    banner.textContent = '\u26A0\uFE0F Danger Will Robinson, Do Not Leave This Page Until Sync is Complete \u26A0\uFE0F';
    const syncSection = document.querySelector('.stage-sync-section');
    if (syncSection) {
      syncSection.parentNode.insertBefore(banner, syncSection);
    }
    return banner;
  }

  /**
   * Show or hide the sync warning banner
   */
  setSyncWarningVisible(visible) {
    if (this.syncWarningBanner) {
      this.syncWarningBanner.style.display = visible ? 'block' : 'none';
    }
  }
  showProgress(message, percentage = 0) {
    if (this.stageProgress) {
      this.stageProgress.style.display = 'block';
      this.stageProgress.style.opacity = '1';
      this.stageProgress.style.transition = 'opacity 0.3s ease-in';
    }
    if (this.stageProgressFill) {
      this.stageProgressFill.style.width = `${percentage}%`;
    }
    if (this.stageProgressText) {
      this.stageProgressText.textContent = message;
    }
  }

  /**
   * Show notice using dialog
   */
  showNotice(type, message) {
    // Get title based on type
    const titles = {
      success: 'Success',
      error: 'Error',
      warning: 'Warning',
      info: 'Information'
    };
    const title = titles[type] || 'Notification';

    // Show dialog based on type
    switch (type) {
      case 'success':
        _modules_sync_dialog_js__WEBPACK_IMPORTED_MODULE_0__.syncDialog.showSuccess(title, message);
        break;
      case 'error':
        _modules_sync_dialog_js__WEBPACK_IMPORTED_MODULE_0__.syncDialog.showError(title, message);
        break;
      case 'warning':
        _modules_sync_dialog_js__WEBPACK_IMPORTED_MODULE_0__.syncDialog.showWarning(title, message);
        break;
      case 'info':
      default:
        _modules_sync_dialog_js__WEBPACK_IMPORTED_MODULE_0__.syncDialog.showInfo(title, message);
        break;
    }
  }

  /**
   * Fade out element
   */
  fadeOut(element, callback) {
    if (!element) return;
    element.style.transition = 'opacity 0.3s ease-out';
    element.style.opacity = '0';
    setTimeout(() => {
      element.style.display = 'none';
      // Reset opacity for next time (important for progress bar)
      element.style.opacity = '1';
      if (callback) callback();
    }, 300);
  }

  /**
   * Make AJAX request
   */
  async makeAjaxRequest(action, data = {}, timeout = 30000) {
    // Build form data
    const formData = new FormData();
    formData.append('action', action);
    formData.append('nonce', window.bragBookSync?.sync_nonce || '');

    // Add any additional data
    for (const [key, value] of Object.entries(data)) {
      formData.append(key, value);
    }

    // Create abort controller for timeout
    const controller = new AbortController();
    const timeoutId = setTimeout(() => controller.abort(), timeout);
    try {
      const response = await fetch(window.ajaxurl || window.bragBookSync?.ajax_url || '/wp-admin/admin-ajax.php', {
        method: 'POST',
        body: formData,
        signal: controller.signal
      });
      clearTimeout(timeoutId);
      if (!response.ok) {
        throw new Error(`HTTP error! status: ${response.status}`);
      }
      const result = await response.json();
      return result;
    } catch (error) {
      clearTimeout(timeoutId);
      if (error.name === 'AbortError') {
        throw new Error('Request timeout');
      }
      throw error;
    }
  }
}

// Add spin animation CSS and button styling
const addStyles = () => {
  const style = document.createElement('style');
  style.textContent = `
		.spin {
			animation: spin 1s linear infinite;
		}
		@keyframes spin {
			0% { transform: rotate(0deg); }
			100% { transform: rotate(360deg); }
		}
		.stage-sync-section .dashicons-yes {
			font-size: 16px;
			line-height: 20px;
			height: 20px;
			width: 16px;
		}
		.stage-sync-section .dashicons-no {
			font-size: 16px;
			line-height: 20px;
			height: 20px;
			width: 16px;
		}
		/* Stage buttons - shared layout (must apply regardless of button/button-primary class) */
		.stage-sync-buttons .stage-button {
			display: inline-flex !important;
			align-items: center !important;
			justify-content: flex-start !important;
			gap: 0.625rem !important;
		}
		/* Stage buttons - non-active state */
		.stage-sync-buttons .stage-button.button {
			background: #f8fafc !important;
			border-color: #e2e8f0 !important;
			color: #334155 !important;
		}
		.stage-sync-buttons .stage-button.button:hover:not(:disabled) {
			background: white !important;
			border-color: #fca5a5 !important;
			color: #0f172a !important;
		}
		/* Stage buttons - active button is brand red */
		.stage-sync-buttons .stage-button.button-primary {
			background: #CC0000 !important;
			border-color: #CC0000 !important;
			color: white !important;
		}
		.stage-sync-buttons .stage-button.button-primary:hover:not(:disabled) {
			background: #aa0000 !important;
			border-color: #aa0000 !important;
		}
		/* Active stage badge turns white on red button */
		.stage-sync-buttons .stage-button.button-primary .stage-btn-number {
			background: rgba(255, 255, 255, 0.2) !important;
			color: white !important;
		}
		/* Full sync button hover state */
		#full-sync-btn:hover:not(:disabled) {
			background: #1e293b !important;
			border-color: #1e293b !important;
		}
		/* Disabled button styles */
		.stage-sync-buttons .stage-button:disabled {
			opacity: 0.5;
			cursor: not-allowed;
			background: #f5f5f5 !important;
			color: #999 !important;
			border-color: #ddd !important;
		}
	`;
  document.head.appendChild(style);
};

// Initialize on DOMContentLoaded
document.addEventListener('DOMContentLoaded', () => {
  // Only initialize on sync page
  if (document.getElementById('stage-1-btn')) {
    addStyles();
    new StageSyncManager();
  }
});
}();
/******/ })()
;
//# sourceMappingURL=brag-book-gallery-stage-sync.js.map