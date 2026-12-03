/**
 * Admin Forms JavaScript
 * Handles form interactions, field visibility, button states, etc.
 */

/**
 * Disable/hide submit buttons
 * Used when form is being processed to prevent duplicate submissions
 *
 * @param {string|Array} buttonIds Single ID, comma-separated IDs, or array of IDs
 */
function disable_buttons(buttonIds) {
	var ids = Array.isArray(buttonIds) ? buttonIds :
	          typeof buttonIds === 'string' ? buttonIds.split(',') : [buttonIds];

	ids.forEach(function(id) {
		var elem = document.getElementById(id.trim());
		if(elem) {
			elem.style.display = 'none';
		}
	});
}

/**
 * Check radio button by name and value
 * Used to programmatically select radio options
 *
 * @param {string} name Radio button name attribute
 * @param {string|number} value Radio button value
 */
function check_radio(name, value) {
	var radios = document.querySelectorAll('input[name="'+name+'"]');
	radios.forEach(function(radio) {
		radio.checked = (radio.value == value);
	});
}

/**
 * Toggle element visibility
 *
 * @param {string} elementId Element ID
 * @param {boolean} show True to show, false to hide
 */
function toggle_visibility(elementId, show) {
	var elem = document.getElementById(elementId);
	if(elem) {
		elem.style.display = show ? '' : 'none';
	}
}

/**
 * Basic form validation
 * Checks required fields are not empty
 *
 * @param {string} formId Form ID
 * @returns {boolean} True if form valid
 */
function form_validation(formId) {
	var form = document.getElementById(formId);
	if(!form) form = document.querySelector('form');

	var requiredFields = form.querySelectorAll('[required]');
	var valid = true;

	requiredFields.forEach(function(field) {
		if(!field.value || field.value.trim() === '') {
			field.style.backgroundColor = '#ffcccc';
			valid = false;
		} else {
			field.style.backgroundColor = '';
		}
	});

	return valid;
}

/**
 * Show/hide dependent form sections
 * Used for conditional form field display
 *
 * @param {string} conditionValue Value that determines visibility
 * @param {Object} visibilityMap Map of condition values to element IDs
 *                 e.g. {0: 'section1', 1: 'section2', 2: 'section3'}
 */
function show_form_sections(conditionValue, visibilityMap) {
	Object.keys(visibilityMap).forEach(function(key) {
		var elemId = visibilityMap[key];
		var elem = document.getElementById(elemId);
		if(elem) {
			elem.style.display = (key == conditionValue) ? '' : 'none';
		}
	});
}

/**
 * Enable/disable form fields
 * Used to lock fields based on conditions
 *
 * @param {Array} fieldNames Field name attributes
 * @param {boolean} enable True to enable, false to disable
 */
function set_field_state(fieldNames, enable) {
	fieldNames.forEach(function(name) {
		var fields = document.querySelectorAll('[name="'+name+'"]');
		fields.forEach(function(field) {
			field.disabled = !enable;
		});
	});
}

/**
 * Refresh dependent form fields based on checkbox state
 * Used for conditional field enabling/disabling
 */
function refresh_create() {
	var createAtUse = document.getElementById('create_at_use');
	var createAtDate = document.getElementById('create_at_date');
	var createAtTime = document.getElementById('create_at_time');

	if(createAtUse && createAtDate && createAtTime) {
		var isDisabled = createAtUse.checked;
		createAtDate.disabled = isDisabled;
		createAtTime.disabled = isDisabled;
	}
}

/**
 * Toggle element visibility (show/hide)
 * @param {string} elementId Element ID
 */
function toogle_pic(elementId) {
	elementId = elementId || 'pic_extended';
	var elem = document.getElementById(elementId);
	if(elem) {
		elem.style.display = (elem.style.display === 'none') ? '' : 'none';
	}
}

/**
 * Keeps a copy of every chosen upload file in memory.
 *
 * On Android, a file input only holds a reference to the file (often a
 * content provider of WhatsApp, Google Drive or "Downloads"); Chrome reads
 * it when the form is sent. If the file changed or its temporary copy was
 * dropped in between, Chrome cancels the whole submission with
 * ERR_UPLOAD_FILE_CHANGED - the server never sees the request. Reading the
 * file right after it was chosen and putting that copy back into the
 * input makes the submission independent of the original.
 *
 * Inputs with data-no-buffer (they read their files themselves, e.g. the
 * gallery upload) and selections above 40 MB are left alone.
 */
(function () {
	'use strict';

	var LIMIT = 40 * 1024 * 1024;
	var pending = new WeakMap();

	function message(input, text) {
		var note = input.parentNode && input.parentNode.querySelector('.upload-buffer-error');
		if (!text) {
			if (note) {
				note.remove();
			}
			return;
		}
		if (!note) {
			note = document.createElement('div');
			note.className = 'field-error upload-buffer-error';
			input.insertAdjacentElement('afterend', note);
		}
		note.textContent = text;
	}

	document.addEventListener('change', function (event) {
		var input = event.target;
		if (!(input instanceof HTMLInputElement) || input.type !== 'file' || input.hasAttribute('data-no-buffer')
			|| !input.files || input.files.length === 0 || typeof DataTransfer !== 'function') {
			return;
		}
		input.removeAttribute('data-buffered');
		var files = Array.prototype.slice.call(input.files);
		var total = files.reduce(function (sum, file) { return sum + file.size; }, 0);
		if (total > LIMIT) {
			return;
		}

		var copy = Promise.all(files.map(function (file) {
			return file.arrayBuffer().then(function (buffer) {
				return new File([buffer], file.name, { type: file.type, lastModified: file.lastModified });
			});
		})).then(function (copies) {
			var transfer = new DataTransfer();
			copies.forEach(function (file) {
				transfer.items.add(file);
			});
			input.files = transfer.files;
			input.setAttribute('data-buffered', '');
			message(input, '');
		}, function () {
			input.value = '';
			message(input, 'Die Datei lässt sich nicht lesen. Bitte erneut auswählen - '
				+ 'oder sie zuerst auf dem Gerät speichern (z. B. in „Downloads“) und von dort wählen.');
		});

		if (input.form) {
			pending.set(input.form, copy);
			copy.then(function () {
				if (pending.get(input.form) === copy) {
					pending.delete(input.form);
				}
			});
		}
	}, true);

	// Sent before the copy was ready: wait for it, then send again
	document.addEventListener('submit', function (event) {
		var form = event.target;
		var copy = pending.get(form);
		if (!copy) {
			return;
		}
		event.preventDefault();
		var submitter = event.submitter;
		copy.then(function () {
			pending.delete(form);
			if (typeof form.requestSubmit === 'function') {
				form.requestSubmit(submitter || undefined);
			} else {
				form.submit();
			}
		});
	}, true);
})();
