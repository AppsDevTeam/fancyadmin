import { onContentLoaded } from './naja';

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
