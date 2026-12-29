/**
 * Fotky v administraci (ImageFieldsTrait, ImageColumn):
 * - data-fa-object-position / data-fa-aspect-ratio: bod ořezu a poměr stran přes CSSOM - atribut style by CSP
 *   administrace (style-src bez 'unsafe-inline') zahodila,
 * - data-fa-image-focus: výběr bodu ořezu - klik do celé fotky zapíše polohu (celá % fotky) do skrytých polí
 *   <vlastnost>FocusX/Y a náhledy vedle ukážou ořez tak, jak ho udělá web (object-fit: cover + object-position).
 *   Nově vybraný soubor se ukáže hned a bod se vynuluje - patřil předchozí fotce.
 *
 * run() se spustí s prvním prvkem data-adt-fancyadmin-image, další (boční panel, snippet) hlídá observe().
 */
import { observe } from 'adt-js-components';

const initPicker = (picker) => {
	const form = picker.closest('form');
	if (!form || picker.dataset.focusReady) {
		return;
	}

	const field = (name) => form.querySelector('[name="' + CSS.escape(name) + '"]');
	const inputX = field(picker.dataset.focusX);
	const inputY = field(picker.dataset.focusY);
	const upload = field(picker.dataset.focusUpload);
	const area = picker.querySelector('[data-focus-area]');
	if (!inputX || !inputY || !area) {
		return;
	}
	picker.dataset.focusReady = '1';

	const source = area.querySelector('img');
	const marker = area.querySelector('.fa-image-focus__marker');
	const crops = Array.from(picker.querySelectorAll('.fa-image-focus__frame img'));
	const original = { src: source.getAttribute('src'), x: inputX.value, y: inputY.value };
	let objectUrl = null;

	const render = () => {
		const isSet = inputX.value !== '' && inputY.value !== '';
		const x = isSet ? inputX.value : '50';
		const y = isSet ? inputY.value : '50';
		marker.style.left = x + '%';
		marker.style.top = y + '%';
		marker.classList.toggle('is-default', !isSet);
		crops.forEach((img) => {
			img.style.objectPosition = x + '% ' + y + '%';
		});
	};

	const setFocus = (x, y) => {
		inputX.value = x;
		inputY.value = y;
		render();
	};

	const showImage = (src) => {
		picker.hidden = !src;
		[source, ...crops].forEach((img) => {
			if (src) {
				img.src = src;
			} else {
				img.removeAttribute('src');
			}
		});
	};

	area.addEventListener('click', (e) => {
		const rect = source.getBoundingClientRect();
		const percent = (ratio) => String(Math.round(Math.min(1, Math.max(0, ratio)) * 100));
		setFocus(percent((e.clientX - rect.left) / rect.width), percent((e.clientY - rect.top) / rect.height));
	});

	picker.querySelector('[data-focus-reset]')?.addEventListener('click', () => setFocus('', ''));

	upload?.addEventListener('change', () => {
		if (objectUrl) {
			URL.revokeObjectURL(objectUrl);
			objectUrl = null;
		}
		const file = upload.files && upload.files[0];
		// HEIC prohlížeč neukáže - bod se vybere až po uložení na náhledu
		if (file && file.type.startsWith('image/') && !/hei[cf]$/i.test(file.type)) {
			objectUrl = URL.createObjectURL(file);
			showImage(objectUrl);
			setFocus('', '');
		} else if (file) {
			showImage(null);
			setFocus('', '');
		} else {
			showImage(original.src);
			setFocus(original.x, original.y);
		}
	});

	render();
};

const applyObjectPosition = (el) => {
	el.style.objectPosition = el.dataset.faObjectPosition;
};

const applyAspectRatio = (el) => {
	el.style.aspectRatio = el.dataset.faAspectRatio;
};

const run = () => {
	observe('[data-fa-object-position]', applyObjectPosition);
	observe('[data-fa-aspect-ratio]', applyAspectRatio);
	observe('[data-fa-image-focus]', initPicker);
};

export default { run, initPicker };
