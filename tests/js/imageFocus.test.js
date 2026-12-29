// Fotky v administraci (src/UI/Components/Forms/Image/index.js): bod ořezu a poměr stran přes CSSOM (CSP bez
// 'unsafe-inline'), výběr bodu ořezu kliknutím, zrušení bodu a výběr nového souboru.
import { afterEach, describe, expect, it, vi } from 'vitest';
import component from '../../src/UI/Components/Forms/Image/index.js';

const nextTick = () => new Promise((resolve) => setTimeout(resolve));

function render({ x = '', y = '', src = '/data/thumbnails/1/a_480x360_fit_jpg.webp' } = {}) {
	document.body.innerHTML = `<form>
		<input type="file" name="photoUpload">
		<input type="hidden" name="photoFocusX" value="${x}">
		<input type="hidden" name="photoFocusY" value="${y}">
		<div class="fa-image-focus" data-adt-fancyadmin-image data-fa-image-focus data-focus-upload="photoUpload" data-focus-x="photoFocusX" data-focus-y="photoFocusY">
			<div class="fa-image-focus__body">
				<div class="fa-image-focus__source" data-focus-area><img src="${src}" alt=""><span class="fa-image-focus__marker"></span></div>
				<div class="fa-image-focus__crops"><figure class="fa-image-focus__crop"><div class="fa-image-focus__frame" data-fa-aspect-ratio="100 / 80"><img src="${src}" alt=""></div></figure></div>
			</div>
			<button type="button" data-focus-reset>Zrušit bod</button>
		</div>
	</form>`;
	const picker = document.querySelector('[data-fa-image-focus]');
	const source = picker.querySelector('[data-focus-area] img');
	source.getBoundingClientRect = () => ({ left: 100, top: 50, width: 200, height: 100 });
	return {
		picker,
		form: document.querySelector('form'),
		x: document.querySelector('[name=photoFocusX]'),
		y: document.querySelector('[name=photoFocusY]'),
		upload: document.querySelector('[name=photoUpload]'),
		marker: picker.querySelector('.fa-image-focus__marker'),
		crop: picker.querySelector('.fa-image-focus__frame img'),
		source,
	};
}

afterEach(() => {
	document.body.innerHTML = '';
	vi.restoreAllMocks();
});

describe('výběr bodu ořezu', () => {
	it('bez bodu ukazuje střed, klik zapíše celá procenta a posune ořez', () => {
		const el = render();
		component.initPicker(el.picker);
		expect(el.marker.style.left).toBe('50%');
		expect(el.marker.classList.contains('is-default')).toBe(true);

		el.picker.querySelector('[data-focus-area]').dispatchEvent(new MouseEvent('click', { clientX: 160, clientY: 125, bubbles: true }));
		expect([el.x.value, el.y.value]).toEqual(['30', '75']);
		expect(el.crop.style.objectPosition).toBe('30% 75%');
		expect(el.marker.classList.contains('is-default')).toBe(false);
	});

	it('klik mimo fotku se ořízne na 0-100 %, zrušení bodu vrátí střed', () => {
		const el = render({ x: '10', y: '20' });
		component.initPicker(el.picker);
		expect(el.crop.style.objectPosition).toBe('10% 20%');

		el.picker.querySelector('[data-focus-area]').dispatchEvent(new MouseEvent('click', { clientX: 500, clientY: 0, bubbles: true }));
		expect([el.x.value, el.y.value]).toEqual(['100', '0']);

		el.picker.querySelector('[data-focus-reset]').click();
		expect([el.x.value, el.y.value]).toEqual(['', '']);
		expect(el.crop.style.objectPosition).toBe('50% 50%');
	});

	it('nový soubor se ukáže hned a bod se vynuluje, zrušený výběr vrátí uloženou fotku i bod', () => {
		const el = render({ x: '10', y: '20' });
		URL.createObjectURL = vi.fn(() => 'blob:nova');
		URL.revokeObjectURL = vi.fn();
		component.initPicker(el.picker);

		Object.defineProperty(el.upload, 'files', { configurable: true, value: [new File(['x'], 'nova.jpg', { type: 'image/jpeg' })] });
		el.upload.dispatchEvent(new Event('change'));
		expect(el.source.getAttribute('src')).toBe('blob:nova');
		expect([el.x.value, el.y.value]).toEqual(['', '']);

		Object.defineProperty(el.upload, 'files', { configurable: true, value: [] });
		el.upload.dispatchEvent(new Event('change'));
		expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:nova');
		expect(el.source.getAttribute('src')).toBe('/data/thumbnails/1/a_480x360_fit_jpg.webp');
		expect([el.x.value, el.y.value]).toEqual(['10', '20']);
	});

	it('HEIC prohlížeč neukáže - výběr se skryje, bod vynuluje', () => {
		const el = render({ x: '10', y: '20' });
		component.initPicker(el.picker);
		Object.defineProperty(el.upload, 'files', { configurable: true, value: [new File(['x'], 'IMG.heic', { type: 'image/heic' })] });
		el.upload.dispatchEvent(new Event('change'));
		expect(el.picker.hidden).toBe(true);
		expect([el.x.value, el.y.value]).toEqual(['', '']);
	});

	it('druhá inicializace stejného výběru nepřidá posluchače znovu', () => {
		const el = render();
		component.initPicker(el.picker);
		component.initPicker(el.picker);
		el.picker.querySelector('[data-focus-reset]').click();
		expect(el.picker.dataset.focusReady).toBe('1');
	});
});

describe('run(): CSSOM místo atributu style', () => {
	it('bod ořezu a poměr stran i u prvků přidaných později (snippet, boční panel)', async () => {
		component.run();
		document.body.insertAdjacentHTML('beforeend', '<img class="fa-image-cell" data-adt-fancyadmin-image data-fa-object-position="25% 60%"><div data-fa-aspect-ratio="16 / 9"></div>');
		await nextTick();
		expect(document.querySelector('.fa-image-cell').style.objectPosition).toBe('25% 60%');
		expect(document.querySelector('[data-fa-aspect-ratio]').style.aspectRatio).toBe('16 / 9');
		expect(document.querySelector('.fa-image-cell').getAttribute('style')).not.toContain('url');
	});
});
