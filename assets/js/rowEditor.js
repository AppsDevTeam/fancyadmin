// Tabulka opakovaných řádků (docs/form-components.md) nad builtiny Replicator a ReplicatorRows: řádky přidává
// a odebírá builtin, modul jen přepíná prázdný stav, zvýrazní nový řádek a přesune na něj fokus.
import { observe } from 'adt-js-components';

const FIELD = 'input:not([type=hidden]), select, textarea';

function sync(root) {
	const body = root.querySelector('[data-adt-replicator]');
	const hasRows = !!body?.querySelector(':scope > [data-adt-replicator-item]');
	const table = root.querySelector('[data-fa-row-editor-table]');
	const empty = root.querySelector('[data-fa-row-editor-empty]');
	if (table) {
		table.hidden = !hasRows;
	}
	if (empty) {
		empty.hidden = hasRows;
	}
}

function init(root) {
	if (root.dataset.faRowEditorReady) {
		return;
	}
	root.dataset.faRowEditorReady = '1';

	const body = root.querySelector('[data-adt-replicator]');
	if (!body) {
		return;
	}

	new MutationObserver((mutations) => {
		const added = mutations.flatMap((mutation) => [...mutation.addedNodes]).filter((node) => node.matches?.('[data-adt-replicator-item]'));
		sync(root);
		added.forEach((row) => row.classList.add('is-new'));
		added[0]?.querySelector(FIELD)?.focus();
	}).observe(body, { childList: true });

	sync(root);
}

export const stopObserving = observe('[data-fa-row-editor]', init);
