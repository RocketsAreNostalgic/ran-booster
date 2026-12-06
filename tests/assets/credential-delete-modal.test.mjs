import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-secure-inputs.js', import.meta.url),
	'utf8'
);

function loadPopulateDeleteCredentialModal(translations = {}) {
	const signature =
		'\tfunction populateDeleteCredentialModal(modal, button) {';
	const start = source.indexOf(signature);

	assert.notEqual(
		start,
		-1,
		'The credential deletion modal population function must exist.'
	);

	let depth = 0;
	let end = -1;
	for (
		let index = source.indexOf('{', start);
		index < source.length;
		index++
	) {
		if (source[index] === '{') {
			depth += 1;
		} else if (source[index] === '}') {
			depth -= 1;
			if (depth === 0) {
				end = index + 1;
				break;
			}
		}
	}

	assert.notEqual(
		end,
		-1,
		'The credential deletion modal population function must be complete.'
	);

	const i18n = {
		__(text) {
			return translations[text] || text;
		},
		_n(singular, plural, count) {
			return (
				translations[count === 1 ? singular : plural] ||
				(count === 1 ? singular : plural)
			);
		},
		sprintf(template, ...values) {
			let index = 0;
			return template.replace(/%(?:\d+\$)?[ds]/g, function () {
				const value = values[index];
				index += 1;
				return String(value);
			});
		},
	};

	return Function(
		'__',
		'_n',
		'sprintf',
		`"use strict"; return (${source.slice(start, end)});`
	)(i18n.__, i18n._n, i18n.sprintf);
}

function modalFixture(replacementOptions = []) {
	const options = [
		{ value: '', disabled: false, hidden: false },
		{
			value: ':default',
			label: 'Default / public repository',
			disabled: false,
			hidden: false,
		},
		...replacementOptions.map((option) => ({
			value: option.id,
			label: option.label,
			disabled: false,
			hidden: false,
		})),
	];
	const replacementSelect = {
		value: '',
		disabled: true,
		required: false,
		options,
	};
	const elements = {
		inUse: toggleableElement(),
		unused: toggleableElement(),
		publicDefault: toggleableElement(),
		packages: toggleableElement(),
		replacementField: toggleableElement(),
		replacementSelect,
		packageList: {
			children: [],
			replaceChildren() {
				this.children = [];
			},
			appendChild(child) {
				this.children.push(child);
			},
		},
		confirm: { disabled: false },
		label: { textContent: '' },
	};
	const idInput = { value: '' };
	const form = {
		elements: {
			'ran_booster[id]': idInput,
			'ran_booster[replacement_id]': replacementSelect,
		},
		resetCalled: false,
		reset() {
			this.resetCalled = true;
			idInput.value = '';
			replacementSelect.value = '';
		},
	};
	const selectors = {
		form,
		'[data-delete-credential-in-use]': elements.inUse,
		'[data-delete-credential-unused]': elements.unused,
		'[data-delete-credential-public-default]': elements.publicDefault,
		'[data-delete-credential-packages]': elements.packages,
		'[data-delete-credential-package-list]': elements.packageList,
		'[data-delete-credential-replacement-field]': elements.replacementField,
		'[data-delete-credential-replacement]': elements.replacementSelect,
		'[data-delete-credential-confirm]': elements.confirm,
		'[data-delete-credential-label]': elements.label,
	};
	const templates = {
		'usage-deployment': {
			content: {
				cloneNode(deep) {
					assert.equal(deep, true);
					return { type: 'package-links' };
				},
			},
		},
	};

	return {
		elements,
		form,
		idInput,
		modal: {
			ownerDocument: {
				getElementById(id) {
					return templates[id] ?? null;
				},
			},
			querySelector(selector) {
				return selectors[selector];
			},
		},
	};
}

function toggleableElement() {
	return {
		hidden: false,
		textContent: '',
		toggleAttribute(attribute, force) {
			assert.equal(attribute, 'hidden');
			this.hidden = force;
		},
	};
}

function deleteButton(attributes) {
	return {
		getAttribute(attribute) {
			return attributes[attribute] ?? null;
		},
	};
}

test('unused credential can be confirmed and shows public lookup fallback', () => {
	const populateDeleteCredentialModal = loadPopulateDeleteCredentialModal();
	const fixture = modalFixture();
	const button = deleteButton({
		'data-id': 'public-search',
		'data-label': 'Public search',
		'data-usage-total': '0',
		'data-usage-listed': '0',
		'data-public-lookup-default': '1',
	});

	populateDeleteCredentialModal(fixture.modal, button);

	assert.equal(fixture.form.resetCalled, true);
	assert.equal(fixture.idInput.value, 'public-search');
	assert.equal(fixture.elements.label.textContent, '“Public search”');
	assert.equal(fixture.elements.unused.hidden, false);
	assert.equal(fixture.elements.inUse.hidden, true);
	assert.equal(fixture.elements.packages.hidden, true);
	assert.deepEqual(fixture.elements.packageList.children, []);
	assert.equal(fixture.elements.publicDefault.hidden, false);
	assert.equal(fixture.elements.confirm.disabled, false);
});

test('sole in-use credential is never blocked and offers Default / public repository replacement', () => {
	const populateDeleteCredentialModal = loadPopulateDeleteCredentialModal();
	const fixture = modalFixture([]);
	const button = deleteButton({
		'data-id': 'deployment',
		'data-label': 'Deployment',
		'data-usage-total': '2',
		'data-usage-listed': '2',
		'data-usage-template': 'usage-deployment',
		'data-public-lookup-default': '0',
	});

	populateDeleteCredentialModal(fixture.modal, button);

	assert.equal(fixture.elements.unused.hidden, true);
	assert.equal(fixture.elements.inUse.hidden, false);
	assert.equal(
		fixture.elements.inUse.textContent,
		'This credential is used by 2 managed packages.'
	);
	assert.equal(fixture.elements.packages.hidden, false);
	assert.deepEqual(fixture.elements.packageList.children, [
		{ type: 'package-links' },
	]);
	assert.equal(fixture.elements.replacementField.hidden, false);
	assert.equal(fixture.elements.replacementSelect.disabled, false);
	assert.equal(fixture.elements.replacementSelect.required, true);
	assert.equal(
		fixture.elements.replacementSelect.options[1].value,
		':default'
	);
	assert.equal(fixture.elements.replacementSelect.options[1].disabled, false);
	assert.equal(fixture.elements.replacementSelect.options[1].hidden, false);
	assert.equal(fixture.elements.publicDefault.hidden, true);
	assert.equal(fixture.elements.confirm.disabled, false);
});

test('credential still in use offers Default / public repository and other saved credentials', () => {
	const populateDeleteCredentialModal = loadPopulateDeleteCredentialModal();
	const fixture = modalFixture([
		{ id: 'deployment', label: 'Deployment' },
		{ id: 'backup', label: 'Backup' },
	]);
	const button = deleteButton({
		'data-id': 'deployment',
		'data-label': 'Deployment',
		'data-usage-total': '1',
		'data-usage-listed': '1',
		'data-usage-template': 'usage-deployment',
		'data-public-lookup-default': '0',
	});

	populateDeleteCredentialModal(fixture.modal, button);

	assert.equal(fixture.elements.unused.hidden, true);
	assert.equal(fixture.elements.inUse.hidden, false);
	assert.equal(
		fixture.elements.inUse.textContent,
		'This credential is used by 1 managed package.'
	);
	assert.equal(fixture.elements.packages.hidden, false);
	assert.equal(fixture.elements.replacementField.hidden, false);
	assert.equal(fixture.elements.replacementSelect.disabled, false);
	assert.equal(fixture.elements.replacementSelect.required, true);
	assert.equal(
		fixture.elements.replacementSelect.options[1].value,
		':default'
	);
	assert.equal(fixture.elements.replacementSelect.options[1].disabled, false);
	assert.equal(fixture.elements.replacementSelect.options[1].hidden, false);
	assert.equal(fixture.elements.replacementSelect.options[2].disabled, true);
	assert.equal(fixture.elements.replacementSelect.options[2].hidden, true);
	assert.equal(fixture.elements.replacementSelect.options[3].disabled, false);
	assert.equal(fixture.elements.replacementSelect.options[3].hidden, false);
	assert.equal(fixture.elements.confirm.disabled, false);
});

test('switching credentials clears package links and replacement controls that no longer apply', () => {
	const populateDeleteCredentialModal = loadPopulateDeleteCredentialModal();
	const fixture = modalFixture([
		{ id: 'deployment', label: 'Deployment' },
		{ id: 'unused', label: 'Unused' },
	]);

	populateDeleteCredentialModal(
		fixture.modal,
		deleteButton({
			'data-id': 'deployment',
			'data-label': 'Deployment',
			'data-usage-total': '2',
			'data-usage-listed': '2',
			'data-usage-template': 'usage-deployment',
			'data-public-lookup-default': '0',
		})
	);
	populateDeleteCredentialModal(
		fixture.modal,
		deleteButton({
			'data-id': 'unused',
			'data-label': 'Unused',
			'data-usage-total': '0',
			'data-usage-listed': '0',
			'data-public-lookup-default': '0',
		})
	);

	assert.equal(fixture.elements.packages.hidden, true);
	assert.deepEqual(fixture.elements.packageList.children, []);
	assert.equal(fixture.elements.replacementField.hidden, true);
	assert.equal(fixture.elements.replacementSelect.disabled, true);
});

test('unverifiable usage fails closed', () => {
	const populateDeleteCredentialModal = loadPopulateDeleteCredentialModal();
	const fixture = modalFixture([
		{ id: 'unknown', label: 'Unknown' },
		{ id: 'backup', label: 'Backup' },
	]);
	const button = deleteButton({
		'data-id': 'unknown',
		'data-label': 'Unknown',
		'data-usage-total': '',
		'data-usage-listed': '0',
		'data-public-lookup-default': '0',
	});

	populateDeleteCredentialModal(fixture.modal, button);

	assert.equal(fixture.elements.unused.hidden, true);
	assert.equal(fixture.elements.inUse.hidden, true);
	assert.equal(fixture.elements.packages.hidden, true);
	assert.equal(fixture.elements.replacementField.hidden, true);
	assert.equal(fixture.elements.replacementSelect.disabled, true);
	assert.deepEqual(fixture.elements.packageList.children, []);
	assert.equal(fixture.elements.confirm.disabled, true);
});

test('translated in-use notice renders accurately while allowing replacement selection', () => {
	const populateDeleteCredentialModal = loadPopulateDeleteCredentialModal({
		'This credential is used by %d managed packages.':
			'Cet identifiant est utilisé par %d paquets gérés.',
	});
	const fixture = modalFixture([]);

	populateDeleteCredentialModal(
		fixture.modal,
		deleteButton({
			'data-id': 'deployment',
			'data-label': 'Deployment',
			'data-usage-total': '2',
			'data-usage-listed': '0',
			'data-public-lookup-default': '0',
		})
	);

	assert.equal(
		fixture.elements.inUse.textContent,
		'Cet identifiant est utilisé par 2 paquets gérés.'
	);
	assert.equal(fixture.elements.replacementField.hidden, false);
	assert.equal(fixture.elements.confirm.disabled, false);
});
