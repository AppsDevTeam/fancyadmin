import naja from 'naja';

// Komponenta se spouští pro každý prvek s data-adt-js-components, obsluha kliknutí je delegovaná na document jen jednou
let bound = false;

const run = () => {
    if (bound) {
        return;
    }
    bound = true;

    document.addEventListener('click', (e) => {
        const button = e.target instanceof Element ? e.target.closest('[data-sign-in-as-identity-url]') : null;
        if (!button) {
            return;
        }
        e.preventDefault();
        const buttonText = button.getAttribute('data-button-text');

        naja.makeRequest('GET', button.getAttribute('data-sign-in-as-identity-url'), null, { history: false, unique: false }).then(function (payload) {
            // Modal s tlačítkem
            const modal = document.createElement('div');
            modal.style.position = 'fixed';
            modal.style.top = '50%';
            modal.style.left = '50%';
            modal.style.transform = 'translate(-50%, -50%)';
            modal.style.padding = '20px';
            modal.style.minWidth = '300px';
            modal.style.backgroundColor = '#fff';
            modal.style.boxShadow = '0 4px 8px rgba(0, 0, 0, 0.2)';
            modal.style.zIndex = '1000';
            modal.style.textAlign = 'center';
            modal.style.display = 'flex';
            modal.style.justifyContent = 'center';
            modal.style.alignItems = 'center';

            // Tlačítko pro zavření (vpravo nahoře)
            const closeButton = document.createElement('button');
            closeButton.textContent = '×';
            closeButton.style.position = 'absolute';
            closeButton.style.top = '10px';
            closeButton.style.right = '10px';
            closeButton.style.background = 'none';
            closeButton.style.border = 'none';
            closeButton.style.fontSize = '26px';
            closeButton.style.cursor = 'pointer';
            closeButton.onclick = () => modal.remove();
            modal.appendChild(closeButton);

            // Tlačítko s odkazem
            const linkButton = document.createElement('a');
            linkButton.href = payload.signAsIdentityLink;
            linkButton.textContent = buttonText;
            linkButton.className = 'btn btn-primary my-5';
            modal.appendChild(linkButton);

            document.body.appendChild(modal);
        });
    });
};

export default { run };
