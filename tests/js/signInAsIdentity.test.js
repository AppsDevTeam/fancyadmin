// Přihlášení za jinou identitu z gridu (SignInAsIdentity): fancyadmin od 2.15 nemá jQuery,
// komponenta dřív spadla na "$ is not defined" a tlačítko nedělalo nic
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import naja from 'naja';

let component;

beforeAll(async () => {
	component = (await import('../../src/UI/Components/Grids/Traits/SignInAsIdentity/index.js')).default;
});

beforeEach(() => {
	document.body.innerHTML = '<button data-sign-in-as-identity-url="/identities?do=signInAs&id=5" data-button-text="Přihlásit se">Jako</button>';
	vi.restoreAllMocks();
});

describe('přihlášení za identitu', () => {
	it('klik načte odkaz a ukáže tlačítko s ním, i když se komponenta spustí víckrát', async () => {
		const request = vi.spyOn(naja, 'makeRequest').mockResolvedValue({ signAsIdentityLink: '/sign/as/abc' });
		component.run();
		component.run();

		document.querySelector('button').click();
		await Promise.resolve();
		await Promise.resolve();

		expect(request).toHaveBeenCalledTimes(1);
		expect(request).toHaveBeenCalledWith('GET', '/identities?do=signInAs&id=5', null, { history: false, unique: false });
		const link = document.querySelector('a.btn-primary');
		expect(link.getAttribute('href')).toBe('/sign/as/abc');
		expect(link.textContent).toBe('Přihlásit se');
	});
});
