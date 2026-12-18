/**
 * Delegovaná obsluha na dokumentu (náhrada `$(document).on(type, selector, fn)`) - funguje i pro prvky
 * vložené později. Handler dostane událost a prvek, který selektoru odpovídá (v jQuery `this`).
 * Nebublající události (focus, blur, mouseenter) je potřeba převést na bublající (focusin, mouseover).
 */
export function delegate(type, selector, handler, options) {
	const listener = (e) => {
		const element = e.target instanceof Element ? e.target.closest(selector) : null;
		if (element) {
			handler(e, element);
		}
	};
	document.addEventListener(type, listener, options);

	return () => document.removeEventListener(type, listener, options);
}

/**
 * Prvky podle selektoru uvnitř kořene i kořen sám (náhrada `$el.find(selector).addBack(selector)`) - snippet
 * z onContentLoaded() bývá sám hledaným prvkem.
 *
 * @param {Element|Document} root
 * @returns {Element[]}
 */
export function queryAll(root, selector) {
	const found = [...root.querySelectorAll(selector)];

	return root instanceof Element && root.matches(selector) ? [root, ...found] : found;
}

/** Zavolá callback po načtení DOM (náhrada `$(fn)` a `$(document).ready(fn)`). */
export function onDomReady(callback) {
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', () => callback(), { once: true });
	} else {
		callback();
	}
}
