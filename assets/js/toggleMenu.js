import { onContentLoaded } from './naja';

function isSubMenuLink(link) {
	const href = link.getAttribute('href');

	return href.startsWith('#') || href.startsWith('.');
}

// Výška obsahu jako dřív jQuery .height() - clientHeight by navíc odečetl vodorovný posuvník
function contentHeight(element) {
	const style = getComputedStyle(element);
	const height = parseFloat(style.height);
	if (style.boxSizing !== 'border-box') {
		return height;
	}

	return height - parseFloat(style.paddingTop) - parseFloat(style.paddingBottom)
		- parseFloat(style.borderTopWidth) - parseFloat(style.borderBottomWidth);
}

onContentLoaded(function (el) {

	setTimeout(() => {
		el.querySelectorAll('.delay-animate').forEach(element => element.classList.remove('delay-animate'));
	}, 250)

	el.querySelectorAll('.bottom-mobile-menu a').forEach(link => link.addEventListener('click', (e) => {
		e.stopPropagation();
		const selector = e.currentTarget.getAttribute('href');
		const hasSubMenu = isSubMenuLink(e.currentTarget);
		const currentIsOpened = e.currentTarget.classList.contains('isOpened');

		document.querySelectorAll('.bottom-mobile-menu a').forEach((menuLink) => {
			if (isSubMenuLink(menuLink)) {
				document.querySelectorAll(menuLink.getAttribute('href')).forEach(subMenu => subMenu.classList.remove('opened'));
			}
			menuLink.classList.remove('isOpened');
		});

		if (hasSubMenu && !currentIsOpened) {
			const subMenus = document.querySelectorAll(selector);
			const isOpened = [...subMenus].some(subMenu => subMenu.classList.contains('opened'));

			subMenus.forEach(subMenu => subMenu.classList.toggle('opened', !isOpened));
			e.currentTarget.classList.toggle('isOpened', !isOpened);
		}

	}))

	el.querySelectorAll('[data-app-container]').forEach((el) => {
		let prevScrollPos = el.scrollTop;
		let top = 0;
		el.addEventListener('scroll', (e) => {
			if (document.documentElement.clientWidth < 575) {
				const innerHeight = el.scrollHeight;
				const outerHeight = contentHeight(el);
				let currentScrollPos = Math.min(Math.max(el.scrollTop, 0), (innerHeight - outerHeight - 80));
				let diff = currentScrollPos - prevScrollPos;

				if ((innerHeight - outerHeight) > 15 && Math.abs(diff) > 0) {
					top = Math.min(Math.max(top + diff, 0), 80);
					prevScrollPos = currentScrollPos;
				}
			} else {
				prevScrollPos = el.scrollTop;
				top = 0;
			}

			document.querySelectorAll('.navbar').forEach(navbar => navbar.style.top = `${0 - top}px`);
		});
	})
});
