import { beforeEach, afterEach, describe, expect, it, vi } from 'vitest';

const panel = (id, expiresAt) => `<div id="${id}" class="persistent-notice"${expiresAt ? ` data-expires-at="${expiresAt}"` : ''}></div>`;
const visible = () => [...document.querySelectorAll('.persistent-notice')].map(notice => notice.id);

describe('trvalé panely', () => {
	beforeEach(() => {
		vi.useFakeTimers();
		vi.resetModules();
	});

	afterEach(() => vi.useRealTimers());

	it('každý panel zmizí až po uplynutí vlastní platnosti', async () => {
		const now = Date.now();
		document.body.innerHTML = panel('trvaly') + panel('pozdeji', now + 60000) + panel('driv', now + 1000) + panel('vyprsel', now - 1);
		await import('../../assets/js/persistentNotice');
		await vi.advanceTimersByTimeAsync(0);
		expect(visible()).toEqual(['trvaly', 'pozdeji', 'driv']);

		await vi.advanceTimersByTimeAsync(1000);
		expect(visible()).toEqual(['trvaly', 'pozdeji']);

		await vi.advanceTimersByTimeAsync(59000);
		expect(visible()).toEqual(['trvaly']);
	});
});
