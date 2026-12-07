// Obrázek hlavičky mřížky (WidgetGridControl::setHeaderImage, assets/js/widgets.js): šablona ho nese
// v data-widget-header-image, do proměnné --fa-widgets-header-image ho dá JS přes CSSOM, protože atribut style
// by CSP bez 'unsafe-inline' ve style-src zablokovala.
import { beforeAll, describe, expect, it } from 'vitest';

let applyHeaderImages;

beforeAll(async () => {
	await import('../../assets/js/_jquery-global.js');
	({ applyHeaderImages } = await import('../../assets/js/widgets.js'));
});

describe('obrázek hlavičky mřížky', () => {
	it('nastaví proměnnou z data atributu', () => {
		document.body.innerHTML = '<div class="fa-widgets-header fa-widgets-header-image" data-widget-header-image="/images/header.webp"></div>';
		applyHeaderImages(document);
		const header = document.querySelector('.fa-widgets-header');
		expect(header.style.getPropertyValue('--fa-widgets-header-image')).toBe('url("/images/header.webp")');
		expect(header.hasAttribute('data-widget-header-image')).toBe(true);
	});

	it('uvozovky a zpětné lomítko v adrese neukončí řetězec url()', () => {
		document.body.innerHTML = '<div data-widget-header-image="/a&quot;b\\c.webp"></div>';
		applyHeaderImages(document);
		expect(document.querySelector('div').style.getPropertyValue('--fa-widgets-header-image')).toBe('url("/a\\"b\\\\c.webp")');
	});

	it('hlavičku bez obrázku nechá být', () => {
		document.body.innerHTML = '<div class="fa-widgets-header"></div>';
		applyHeaderImages(document);
		expect(document.querySelector('div').getAttribute('style')).toBeNull();
	});
});
