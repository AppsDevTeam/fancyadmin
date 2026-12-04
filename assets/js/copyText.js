// Tlačítko s data-adt-copy-text="<text>" zkopíruje text do schránky a potvrdí to hláškou
// (data-adt-copy-text-message, jinak „Zkopírováno do schránky“)
// Ikonka .dropdown-item-copy v položce menu místo hlášky na chvíli ukáže fajfku
import { showFlash } from './flashes';

const COPIED_ICON_MS = 1600;

// Capture: stopPropagation předběhne Bootstrap (menu zůstane otevřené), Naja i odkaz položky
document.addEventListener('click', (event) => {
	const button = event.target.closest('[data-adt-copy-text]');
	if (!button) {
		return;
	}

	event.preventDefault();
	const inline = button.classList.contains('dropdown-item-copy');
	if (inline) {
		event.stopPropagation();
	}

	navigator.clipboard.writeText(button.dataset.adtCopyText).then(() => {
		if (!inline) {
			showFlash(button.dataset.adtCopyTextMessage || 'Zkopírováno do schránky', 'success', 3000);
			return;
		}

		const icon = button.querySelector('i');
		icon.dataset.adtCopyIcon ??= icon.className;
		icon.className = 'fa-solid fa-check';
		button.classList.add('is-copied');
		clearTimeout(button.adtCopyTimer);
		button.adtCopyTimer = setTimeout(() => {
			icon.className = icon.dataset.adtCopyIcon;
			button.classList.remove('is-copied');
		}, COPIED_ICON_MS);
	});
}, true);

// span s role="button" Enter ani mezerník sám neklikne
document.addEventListener('keydown', (event) => {
	if ((event.key === 'Enter' || event.key === ' ') && event.target.matches?.('.dropdown-item-copy[data-adt-copy-text]')) {
		event.preventDefault();
		event.stopPropagation();
		event.target.click();
	}
}, true);
