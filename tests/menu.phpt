<?php

declare(strict_types=1);

use ADT\FancyAdmin\Model\Menu\NavbarMenu;
use ADT\FancyAdmin\Model\Menu\NavbarMenuItem;
use ADT\FancyAdmin\Model\Menu\NavbarMenuState;
use ADT\FancyAdmin\Model\Menu\NavbarSubmenu;
use ADT\FancyAdmin\Model\Menu\NavbarSubmenuHeading;
use ADT\FancyAdmin\Model\Menu\NavbarSubmenuItem;
use ADT\FancyAdmin\Model\Menu\StringResource;
use ADT\FancyAdmin\Model\Menu\UserMenu;
use ADT\FancyAdmin\Model\Menu\UserMenuItem;
use ADT\FancyAdmin\Tests\Fixtures\TestComponent;
use ADT\FancyAdmin\Tests\Fixtures\TestSecurityUser;
use ADT\FancyAdmin\Tests\Fixtures\TestSession;
use Nette\Security\Resource;
use Tester\Assert;

/**
 * Menu administrace - polozky, podmenu, viditelnost podle opravneni a odvozeni ACL zdroju.
 */

require __DIR__ . '/bootstrap.php';


test('zdroj z retezce se chova jako Resource', function () {
	$resource = new StringResource('portalBackoffice.orders');

	Assert::type(Resource::class, $resource);
	Assert::same('portalBackoffice.orders', $resource->getResourceId());
});


test('polozka menu ma vychozi popisek a ikonu', function () {
	$item = new NavbarMenuItem();

	Assert::same('Test', $item->getLabel());
	Assert::same('chart-simple', $item->getFaIcon());
	Assert::null($item->getLink());
	Assert::same([], $item->getLinkArgs());
	Assert::null($item->getSubmenu());
	Assert::null($item->getAclResource());
});


test('polozka menu se nastavuje retezenim', function () {
	$resource = new StringResource('portalBackoffice.orders');
	$item = new NavbarMenuItem()
		->setLabel('Objednavky')
		->setFaIcon('cart')
		->setLink('Orders:default')
		->setLinkArgs(['state' => 'new'])
		->setAclResource($resource);

	Assert::same('Objednavky', $item->getLabel());
	Assert::same('cart', $item->getFaIcon());
	Assert::same('Orders:default', $item->getLink());
	Assert::same(['state' => 'new'], $item->getLinkArgs());
	Assert::same($resource, $item->getAclResource());
});


test('menu drzi polozky v poradi, v jakem prisly', function () {
	$menu = new NavbarMenu();
	$prvni = new NavbarMenuItem()->setLabel('Prvni');
	$druha = new NavbarMenuItem()->setLabel('Druha');

	Assert::same([], $menu->getMenuItems());

	$menu->addMenuItem($prvni)->addMenuItem($druha);

	Assert::same([$prvni, $druha], $menu->getMenuItems());
});


test('podmenu se sklada pres setupSubmenuItems', function () {
	$item = new NavbarMenuItem()->setLabel('Sprava');

	$item->setupSubmenuItems(function (NavbarSubmenu $submenu) {
		$submenu->addHeading('Uzivatele');
		$submenu->addMenuItem(new NavbarSubmenuItem()->setLabel('Identity')->setLink('Identities:default'));
	});

	$submenu = $item->getSubmenu();
	Assert::type(NavbarSubmenu::class, $submenu);
	Assert::count(2, $submenu->getSubMenuItems());
	Assert::type(NavbarSubmenuHeading::class, $submenu->getSubMenuItems()[0]);
	Assert::same('Uzivatele', $submenu->getSubMenuItems()[0]->getLabel());
});


test('opakovane volani setupSubmenuItems podmenu doplnuje', function () {
	$item = new NavbarMenuItem();

	$item->setupSubmenuItems(fn(NavbarSubmenu $s) => $s->addMenuItem(new NavbarSubmenuItem()->setLabel('A')));
	$item->setupSubmenuItems(fn(NavbarSubmenu $s) => $s->addMenuItem(new NavbarSubmenuItem()->setLabel('B')));

	Assert::count(2, $item->getSubmenu()->getSubMenuItems());
});


test('podmenu prebira titulek od rodicovske polozky', function () {
	$parent = new NavbarMenuItem()->setLabel('Sprava');
	$submenu = new NavbarSubmenu($parent);

	Assert::same('Sprava', $submenu->getTitle());
	Assert::same('Vlastni', $submenu->setTitle('Vlastni')->getTitle());
	// Navrat na null znamena zase popisek rodice.
	Assert::same('Sprava', $submenu->setTitle(null)->getTitle());
});


test('polozka bez zdroje a podminky je videt vzdy', function () {
	$item = new NavbarMenuItem()->setLink('Orders:default');
	$user = new TestSecurityUser();

	Assert::true($item->isVisible($user, new TestComponent()));
});


test('polozka se zdrojem potrebuje opravneni', function () {
	$item = new NavbarMenuItem()->setAclResource(new StringResource('portalBackoffice.orders'));
	$component = new TestComponent();

	Assert::false($item->isVisible(new TestSecurityUser(), $component));
	Assert::true($item->isVisible(new TestSecurityUser(['portalBackoffice.orders']), $component));
	Assert::true($item->isVisible(new TestSecurityUser(isAdmin: true), $component));
});


test('podminka rozhoduje o viditelnosti a dostane uzivatele i komponentu', function () {
	$user = new TestSecurityUser();
	$component = new TestComponent();
	$zachyceno = [];

	$item = new NavbarMenuItem()->setCondition(function ($u, $c) use (&$zachyceno) {
		$zachyceno = [$u, $c];
		return false;
	});

	Assert::false($item->isVisible($user, $component));
	Assert::same([$user, $component], $zachyceno);
});


test('zdroj ma prednost pred podminkou', function () {
	// Bez opravneni se podminka uz nevola.
	$volano = false;
	$item = new NavbarMenuItem()
		->setAclResource(new StringResource('portalBackoffice.orders'))
		->setCondition(function () use (&$volano) {
			$volano = true;
			return true;
		});

	Assert::false($item->isVisible(new TestSecurityUser(), new TestComponent()));
	Assert::false($volano);
});


test('polozka s podmenu je povolena, kdyz je videt aspon jedna jeji polozka', function () {
	$item = new NavbarMenuItem();
	$item->setupSubmenuItems(function (NavbarSubmenu $submenu) {
		$submenu->addMenuItem(new NavbarSubmenuItem()->setLink('A:default')->setAclResource(new StringResource('a')));
		$submenu->addMenuItem(new NavbarSubmenuItem()->setLink('B:default')->setAclResource(new StringResource('b')));
	});
	$component = new TestComponent();

	Assert::false($item->isEnabledSubmenu(new TestSecurityUser(), $component));
	Assert::true($item->isEnabledSubmenu(new TestSecurityUser(['b']), $component));
});


test('nadpis v podmenu se do rozhodovani nepocita', function () {
	$item = new NavbarMenuItem();
	$item->setupSubmenuItems(fn(NavbarSubmenu $submenu) => $submenu->addHeading('Sekce'));

	Assert::false($item->isEnabledSubmenu(new TestSecurityUser(), new TestComponent()));
});


test('polozka bez podmenu je povolena', function () {
	$item = new NavbarMenuItem()->setLink('Orders:default');

	Assert::true($item->isEnabledSubmenu(new TestSecurityUser(), new TestComponent()));
});


test('vlastni zdroj polozky rozhodne i o podmenu', function () {
	$item = new NavbarMenuItem()->setAclResource(new StringResource('portalBackoffice.orders'));
	$item->setupSubmenuItems(fn(NavbarSubmenu $s) => $s->addMenuItem(new NavbarSubmenuItem()->setLink('A:default')));
	$component = new TestComponent();

	Assert::false($item->isEnabledSubmenu(new TestSecurityUser(), $component));
	Assert::true($item->isEnabledSubmenu(new TestSecurityUser(['portalBackoffice.orders']), $component));
});


test('nesplnena podminka zavre podmenu', function () {
	$item = new NavbarMenuItem()->setCondition(fn() => false);
	$item->setupSubmenuItems(fn(NavbarSubmenu $s) => $s->addMenuItem(new NavbarSubmenuItem()->setLink('A:default')));

	Assert::false($item->isEnabledSubmenu(new TestSecurityUser(), new TestComponent()));
});


test('aktualni je polozka, na jejiz odkaz se uzivatel diva', function () {
	$item = new NavbarMenuItem()->setLink('Orders:default');

	Assert::true($item->isCurrent(new TestComponent(['Orders:default'])));
	// Položka bez parametrů svítí na všech akcích svého presenteru (detail, úprava)
	Assert::true($item->isCurrent(new TestComponent(['Orders:detail'])));
	Assert::false($item->isCurrent(new TestComponent(['Identities:default'])));
});


test('polozka s podmenu je aktualni i podle sve podpolozky', function () {
	$item = new NavbarMenuItem()->setLink('Sprava:default');
	$item->setupSubmenuItems(function (NavbarSubmenu $submenu) {
		$submenu->addHeading('Sekce');
		$submenu->addMenuItem(new NavbarSubmenuItem()->setLink('Identities:default'));
	});

	Assert::true($item->isCurrent(new TestComponent(['Identities:default'])));
	Assert::false($item->isCurrent(new TestComponent(['Orders:default'])));
});


test('ACL zdroje se odvodi z modulu a nazvu presenteru', function () {
	$menu = new NavbarMenu();
	$menu->addMenuItem(new NavbarMenuItem()->setLink('Devices:default'));
	$menu->addMenuItem(new NavbarMenuItem()->setLink('Orders:detail'));

	$menu->resolveAclResources('PortalBackoffice');

	Assert::same('portalBackoffice.devices', $menu->getMenuItems()[0]->getAclResource()->getResourceId());
	Assert::same('portalBackoffice.orders', $menu->getMenuItems()[1]->getAclResource()->getResourceId());
});


test('rucne nastaveny zdroj se neprepisuje', function () {
	$resource = new StringResource('vlastni.zdroj');
	$menu = new NavbarMenu();
	$menu->addMenuItem(new NavbarMenuItem()->setLink('Devices:default')->setAclResource($resource));

	$menu->resolveAclResources('PortalBackoffice');

	Assert::same($resource, $menu->getMenuItems()[0]->getAclResource());
});


test('polozka bez odkazu zdroj nedostane', function () {
	$menu = new NavbarMenu();
	$menu->addMenuItem(new NavbarMenuItem()->setLabel('Jen rozcestnik'));

	$menu->resolveAclResources('PortalBackoffice');

	Assert::null($menu->getMenuItems()[0]->getAclResource());
});


test('zdroje se odvodi i pro polozky podmenu', function () {
	$item = new NavbarMenuItem()->setLabel('Sprava');
	$item->setupSubmenuItems(function (NavbarSubmenu $submenu) {
		$submenu->addHeading('Uzivatele');
		$submenu->addMenuItem(new NavbarSubmenuItem()->setLink('Identities:default'));
	});
	$menu = new NavbarMenu()->addMenuItem($item);

	$menu->resolveAclResources('PortalCustomer');

	$subItems = $item->getSubmenu()->getSubMenuItems();
	Assert::type(NavbarSubmenuHeading::class, $subItems[0]);
	Assert::same('portalCustomer.identities', $subItems[1]->getAclResource()->getResourceId());
});


test('resolveAclResources vraci menu kvuli retezeni', function () {
	$menu = new NavbarMenu();

	Assert::same($menu, $menu->resolveAclResources('PortalBackoffice'));
});


test('polozka podmenu ma vlastni vychozi hodnoty', function () {
	$item = new NavbarSubmenuItem();

	Assert::same('Test', $item->getLabel());
	Assert::same('chart-simple', $item->getFaIcon());
	Assert::same('#', $item->getLink());
	Assert::same([], $item->getLinkArgs());
	Assert::null($item->getAclResource());
});


test('polozka podmenu se chova stejne jako polozka menu', function () {
	$item = new NavbarSubmenuItem()
		->setLabel('Identity')
		->setFaIcon('users')
		->setLink('Identities:default')
		->setLinkArgs(['id' => 1])
		->setAclResource(new StringResource('portalBackoffice.identities'));

	Assert::same('Identity', $item->getLabel());
	Assert::same('users', $item->getFaIcon());
	Assert::same('Identities:default', $item->getLink());
	Assert::same(['id' => 1], $item->getLinkArgs());
	Assert::true($item->isCurrent(new TestComponent(['Identities:default'])));
	Assert::false($item->isVisible(new TestSecurityUser(), new TestComponent()));
	Assert::true($item->isVisible(new TestSecurityUser(['portalBackoffice.identities']), new TestComponent()));
});


test('nadpis v podmenu nese jen popisek', function () {
	Assert::same('Uzivatele', new NavbarSubmenuHeading('Uzivatele')->getLabel());
});


test('uzivatelske menu ma vychozi polozky zapnute', function () {
	$menu = new UserMenu();

	Assert::true($menu->isAddMyProfileMenuItem());
	Assert::null($menu->getProfileLink());
	Assert::null($menu->getHeaderLines());
	Assert::same([], $menu->getMenuItems());
});


test('hlavicka uzivatelskeho menu bere radky od projektu', function () {
	$menu = new UserMenu()->setHeaderLines([2 => 'Jan', 5 => 'Zakaznicke cislo', 7 => '542-354-1912']);

	Assert::same(['Jan', 'Zakaznicke cislo', '542-354-1912'], $menu->getHeaderLines());
	Assert::null($menu->setHeaderLines(null)->getHeaderLines());
});


test('uzivatelske menu se da nastavit', function () {
	$menu = new UserMenu();
	$item = new UserMenuItem()->setLabel('Odhlasit')->setFaIcon('sign-out')->setLink('Sign:out')->setLinkArgs(['a' => 1]);

	$menu->addMenuItem($item)->setAddMyProfileMenuItem(false)->setProfileLink('Profile:default');

	Assert::same([$item], $menu->getMenuItems());
	Assert::false($menu->isAddMyProfileMenuItem());
	Assert::same('Profile:default', $menu->getProfileLink());
	Assert::same('Odhlasit', $item->getLabel());
	Assert::same('sign-out', $item->getFaIcon());
	Assert::same('Sign:out', $item->getLink());
	Assert::same(['a' => 1], $item->getLinkArgs());
});


test('polozka uzivatelskeho menu pozna aktualni odkaz', function () {
	$item = new UserMenuItem()->setLink('Profile:default');

	Assert::true($item->isCurrent(new TestComponent(['Profile:default'])));
	Assert::false($item->isCurrent(new TestComponent()));
});

test('viditelne polozky podmenu: nadpisy vzdy (vychozi), s setHideEmptyHeadings jen nad viditelnymi polozkami', function () {
	$item = new NavbarMenuItem();
	$item->setupSubmenuItems(function (NavbarSubmenu $submenu) {
		$submenu->setHideEmptyHeadings();
		$submenu->addMenuItem(new NavbarSubmenuItem()->setLabel('Dokumenty'));
		$submenu->addHeading('Vozidla');
		$submenu->addMenuItem(new NavbarSubmenuItem()->setLabel('Nabídka')->setAclResource(new StringResource('vehicles')));
		$submenu->addHeading('Administrace');
		$submenu->addMenuItem(new NavbarSubmenuItem()->setLabel('Pobočky')->setAclResource(new StringResource('branches')));
		$submenu->addMenuItem(new NavbarSubmenuItem()->setLabel('Uživatelé')->setAclResource(new StringResource('users')));
		$submenu->addHeading('Prázdný');
	});
	$labels = fn(TestSecurityUser $user) => array_map(fn($i) => $i->getLabel(), $item->getSubmenu()->getVisibleSubMenuItems($user, new TestComponent()));

	Assert::same(['Dokumenty', 'Administrace', 'Uživatelé'], $labels(new TestSecurityUser(['users'])));
	Assert::same(['Dokumenty', 'Vozidla', 'Nabídka', 'Administrace', 'Pobočky', 'Uživatelé'], $labels(new TestSecurityUser(isAdmin: true)));
	Assert::same(['Dokumenty'], $labels(new TestSecurityUser()));

	// výchozí chování jako dřív: nadpisy se zobrazují vždy, skrývají se jen nedostupné položky
	$item->getSubmenu()->setHideEmptyHeadings(false);
	Assert::same(['Dokumenty', 'Vozidla', 'Administrace', 'Uživatelé', 'Prázdný'], $labels(new TestSecurityUser(['users'])));
});


test('stitek polozky: tecka, cislo nebo nic; Closure dostane presenter az pri vykresleni', function () {
	$item = new NavbarMenuItem();
	Assert::null($item->getBadge());

	foreach ([[true, true], [3, 3], ['nové', 'nové'], [false, null], [0, null], ['', null], [null, null]] as [$value, $expected]) {
		Assert::same($expected, $item->setBadge($value)->getBadge(), var_export($value, true));
	}

	$component = new TestComponent();
	$received = [];
	$item->setBadge(function ($presenter) use (&$received) {
		$received[] = $presenter;
		return 2;
	});
	Assert::same([], $received, 'Closure se vyhodnotí až při čtení');
	Assert::same(2, $item->getBadge($component));
	Assert::same(null, $item->setBadge(fn() => 0)->getBadge());
	Assert::same([$component], $received);
});


test('dalsi atributy odkazu polozky', function () {
	$item = new NavbarMenuItem();
	Assert::same([], $item->getLinkAttributes());
	Assert::same(['data-legacy-panel' => true, 'target' => '_blank'], $item->setLinkAttributes(['data-legacy-panel' => true, 'target' => '_blank'])->getLinkAttributes());
});


test('ikona polozky bez SVG je Font Awesome jako driv', function () {
	$item = new NavbarMenuItem();
	Assert::null($item->getSvgIcon());
	Assert::same('<i class="fa-solid fa-chart-simple"></i>', (string) $item->getIconHtml());
	Assert::same('<i class="fa-solid fa-house"></i>', (string) $item->setFaIcon('house')->getIconHtml());
});


test('SVG ikona z dat cesty se kresli tahem barvy textu', function () {
	$item = (new NavbarMenuItem())->setFaIcon('house')->setSvgIcon('M3 11l9-7 9 7M6 9.5V20h12V9.5');
	Assert::same(
		'<svg class="menu-svg-icon" viewBox="0 0 24 24" width="1em" height="1em" fill="none" stroke="currentColor" stroke-width="1.7"'
		. ' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 11l9-7 9 7M6 9.5V20h12V9.5"></path></svg>',
		(string) $item->getIconHtml(),
	);
	Assert::contains('stroke-width="1.5"', (string) $item->setSvgIcon('M0 0', 1.5)->getIconHtml());
});


test('cele SVG se vlozi, jak je, a null vrati Font Awesome', function () {
	$svg = '<svg class="x" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6"/></svg>';
	$item = (new NavbarMenuItem())->setFaIcon('house')->setSvgIcon($svg);
	Assert::same($svg, (string) $item->getIconHtml());
	Assert::same('<i class="fa-solid fa-house"></i>', (string) $item->setSvgIcon(null)->getIconHtml());
});

function createSettingsMenu(): NavbarMenu
{
	$menu = new NavbarMenu();
	$menu->addMenuItem(
		new NavbarMenuItem()
			->setLabel('Nastavení')
			->setupSubmenuItems(function (NavbarSubmenu $submenu) {
				$submenu->addHeading('Obchod');
				$submenu->addMenuItem(new NavbarSubmenuItem()->setExactLink()->setLabel('Obecné')->setLink('Settings:default'));
				$submenu->addMenuItem(new NavbarSubmenuItem()->setExactLink()->setLabel('SEO')->setLink('Settings:seo'));
				$submenu->addHeading('Katalog');
				$submenu->addMenuItem(new NavbarSubmenuItem()->setExactLink()->setLabel('Produkty')->setLink('Settings:product'));
				$submenu->addMenuItem(new NavbarSubmenuItem()->setExactLink()->setLabel('Kategorie')->setLink('Settings:category'));
				$submenu->addMenuItem(new NavbarSubmenuItem()->setExactLink()->setLabel('Parametry')->setLink('Settings:parameter')->setAclResource(new StringResource('parameters')));
			})
	);
	return $menu;
}

test('lišta na mobilu: prvních pět viditelných položek s odkazem nebo podmenu, klíč = index v menu', function () {
	$menu = new NavbarMenu();
	$menu->addMenuItem(new NavbarMenuItem()->setLabel('Skryta')->setLink('Hidden:default')->setAclResource(new StringResource('hidden')));
	$menu->addMenuItem(new NavbarMenuItem()->setLabel('Bez odkazu'));
	$menu->addMenuItem(new NavbarMenuItem()->setLabel('Sprava')->setupSubmenuItems(function (NavbarSubmenu $submenu) {
		$submenu->addMenuItem(new NavbarSubmenuItem()->setLink('Users:default'));
	}));
	$menu->addMenuItem(new NavbarMenuItem()->setLabel('Mimo lištu')->setLink('Out:default')->setMobileBar(false));
	foreach (['A', 'B', 'C', 'D', 'E'] as $label) {
		$menu->addMenuItem(new NavbarMenuItem()->setLabel($label)->setLink($label . ':default'));
	}

	$items = $menu->getMobileBarItems(new TestSecurityUser(), new TestComponent());

	Assert::same([2, 4, 5, 6, 7], array_keys($items));
	Assert::same(['Sprava', 'A', 'B', 'C', 'D'], array_values(array_map(fn(NavbarMenuItem $item) => $item->getLabel(), $items)));
});


test('lišta na mobilu: označené setMobileBar() mají přednost, ostatní v ní pak nejsou', function () {
	$menu = new NavbarMenu();
	foreach (['A', 'B', 'C'] as $label) {
		$menu->addMenuItem(new NavbarMenuItem()->setLabel($label)->setLink($label . ':default')->setMobileBar($label !== 'B' ? null : true));
	}

	$items = $menu->getMobileBarItems(new TestSecurityUser(), new TestComponent());

	Assert::same([1], array_keys($items));
});


test('naposledy otevřené a zavírací podsekce jsou ve výchozím stavu vypnuté', function () {
	$menu = createSettingsMenu();
	$item = $menu->getMenuItems()[0];
	$session = new TestSession();
	$state = new NavbarMenuState($session->getSection(NavbarMenuState::SESSION_SECTION));
	$menu->setState($state);

	$state->recordVisit($menu, new TestComponent(['Settings:seo']));

	Assert::same(0, $item->getRecentItemsLimit());
	Assert::false($item->getSubmenu()->isCollapsibleHeadings());
	Assert::same([], $session->data[NavbarMenuState::SESSION_SECTION], 'nic se nezapisuje do session');
	Assert::same([], $menu->getRecentItems($item, new TestSecurityUser(isAdmin: true), new TestComponent(['Settings:default'])));

	$state->setHeadingCollapsed('Nastavení', 'Obchod', true);
	Assert::false($menu->isHeadingCollapsed($item, new NavbarSubmenuHeading('Obchod')), 'bez setCollapsibleHeadings() se stav nepoužije');
});

test('naposledy otevřené: nejnovější první, bez aktuální stránky, nejvýš limit, jen viditelné', function () {
	$menu = createSettingsMenu();
	$item = $menu->getMenuItems()[0]->setRecentItems(2);
	$state = new NavbarMenuState(new TestSession()->getSection(NavbarMenuState::SESSION_SECTION));
	$menu->setState($state);
	$labels = fn(array $items) => array_map(fn($i) => $i->getLabel(), $items);
	$admin = new TestSecurityUser(isAdmin: true);

	foreach (['Settings:default', 'Settings:seo', 'Settings:parameter', 'Settings:product', 'Settings:seo'] as $link) {
		$state->recordVisit($menu, new TestComponent([$link]));
	}

	Assert::same(['Produkty', 'Parametry'], $labels($menu->getRecentItems($item, $admin, new TestComponent(['Settings:seo']))));
	Assert::same(['SEO', 'Produkty'], $labels($menu->getRecentItems($item, $admin, new TestComponent(['Settings:category']))));
	Assert::same(['SEO', 'Produkty'], $labels($menu->getRecentItems($item, new TestSecurityUser(), new TestComponent(['Settings:category']))));
	Assert::same(['Produkty'], $labels($menu->getRecentItems($item, new TestSecurityUser(), new TestComponent(['Settings:seo']))), 'Parametry uživatel bez práva nevidí');

	// Stránka mimo podmenu seznam nemění
	$state->recordVisit($menu, new TestComponent(['Orders:default']));
	Assert::same(['SEO', 'Produkty'], $labels($menu->getRecentItems($item, $admin, new TestComponent(['Orders:default']))));
});

test('podsekce: rozdělení viditelných položek a zavírání přes session', function () {
	$menu = createSettingsMenu();
	$item = $menu->getMenuItems()[0];
	$item->getSubmenu()->setCollapsibleHeadings();
	$state = new NavbarMenuState(new TestSession()->getSection(NavbarMenuState::SESSION_SECTION));
	$menu->setState($state);

	$sections = $item->getSubmenu()->getVisibleSections(new TestSecurityUser(), new TestComponent(['Settings:product']));
	Assert::same(['Obchod', 'Katalog'], array_map(fn($s) => $s['heading']->getLabel(), $sections));
	Assert::same(['Produkty', 'Kategorie'], array_map(fn($i) => $i->getLabel(), $sections[1]['items']));
	Assert::same([false, true], array_column($sections, 'current'));

	$catalog = $sections[1]['heading'];
	Assert::false($menu->isHeadingCollapsed($item, $catalog));
	$state->setHeadingCollapsed('Nastavení', 'Katalog', true);
	Assert::true($menu->isHeadingCollapsed($item, $catalog));
	Assert::false($menu->isHeadingCollapsed($item, $sections[0]['heading']));
	$state->setHeadingCollapsed('Nastavení', 'Katalog', false);
	Assert::false($menu->isHeadingCollapsed($item, $catalog));
});

test('zavřených podsekcí si session pamatuje nejvýš 100', function () {
	$session = new TestSession();
	$state = new NavbarMenuState($session->getSection(NavbarMenuState::SESSION_SECTION));
	for ($i = 0; $i < 150; $i++) {
		$state->setHeadingCollapsed('Nastavení', 'Sekce ' . $i, true);
	}

	Assert::count(100, $session->data[NavbarMenuState::SESSION_SECTION]['collapsed']['Nastavení']);
});
