<?php

declare(strict_types=1);

use ADT\FancyAdmin\Model\Menu\NavbarMenuItem;
use ADT\FancyAdmin\Model\Menu\NavbarSubmenu;
use ADT\FancyAdmin\Model\Menu\NavbarSubmenuItem;
use ADT\FancyAdmin\Model\Menu\StringResource;
use ADT\FancyAdmin\Tests\Fixtures\TestComponent;
use ADT\FancyAdmin\Tests\Fixtures\TestSecurityUser;
use Latte\Engine;
use Latte\Essential\TranslatorExtension;
use Nette\Application\UI\Control;
use Tester\Assert;

/**
 * Polozka menu s jedinou viditelnou podpolozkou (NavbarMenuItem::getSingleSubmenuItem()): menu ji nekresli
 * jako rozbalovaci skupinu s jednou volbou, ale jako primy odkaz na tu podpolozku s popiskem a ikonou polozky.
 * Typicky skupina, ze ktere ACL nebo setCondition() nechaly jednu polozku.
 */

require __DIR__ . '/bootstrap.php';


/** Komponenta s odkazem bez routeru: link() vrati cil, aby slo overit, kam polozka vede. */
final class MenuLinkComponent extends Control
{
	public function link(string $destination, $args = []): string
	{
		return '/' . $destination . ($args ? '?' . http_build_query((array) $args) : '');
	}

	public function isLinkCurrent(?string $destination = null, $args = []): bool
	{
		return false;
	}
}


/** Sprava s podpolozkami Profily (bez zdroje, vidi kazdy) a Identity (zdroj identities). */
function adminItem(): NavbarMenuItem
{
	$item = new NavbarMenuItem()->setLabel('Sprava')->setFaIcon('users-gear');
	$item->setupSubmenuItems(function (NavbarSubmenu $submenu) {
		$submenu->addHeading('Uzivatele');
		$submenu->addMenuItem(new NavbarSubmenuItem()->setLabel('Profily')->setLink('Profiles:default'));
		$submenu->addMenuItem(new NavbarSubmenuItem()->setLabel('Identity')->setLink('Identities:default')->setAclResource(new StringResource('identities')));
	});
	return $item;
}


function latte(): Engine
{
	$latte = new Engine();
	$latte->addExtension(new TranslatorExtension(fn(string $message) => $message));
	return $latte;
}


function renderSideMenuItem(NavbarMenuItem $item, TestSecurityUser $user): string
{
	return latte()->renderToString(__DIR__ . '/Fixtures/sideMenuItem.latte', [
		'item' => $item,
		'component' => new MenuLinkComponent(),
		'securityUser' => $user,
	]);
}


test('jedina viditelna podpolozka se vrati, nadpis se nepocita', function () {
	$single = adminItem()->getSingleSubmenuItem(new TestSecurityUser(), new TestComponent());

	Assert::type(NavbarSubmenuItem::class, $single);
	Assert::same('Profiles:default', $single->getLink());
});


test('vic viditelnych podpolozek = normalni podmenu', function () {
	Assert::null(adminItem()->getSingleSubmenuItem(new TestSecurityUser(['identities']), new TestComponent()));
});


test('podpolozku skrytou podminkou nepocita', function () {
	$item = new NavbarMenuItem();
	$item->setupSubmenuItems(function (NavbarSubmenu $submenu) {
		$submenu->addMenuItem(new NavbarSubmenuItem()->setLink('A:default')->setCondition(fn() => false));
		$submenu->addMenuItem(new NavbarSubmenuItem()->setLink('B:default'));
	});

	Assert::same('B:default', $item->getSingleSubmenuItem(new TestSecurityUser(), new TestComponent())?->getLink());
});


test('polozka s vlastnim odkazem, bez podmenu nebo skryta podpolozku nevraci', function () {
	$withLink = adminItem()->setLink('Admin:default');
	$withoutSubmenu = new NavbarMenuItem()->setLink('Orders:default');
	$hidden = adminItem()->setCondition(fn() => false);
	$user = new TestSecurityUser();

	Assert::null($withLink->getSingleSubmenuItem($user, new TestComponent()));
	Assert::null($withoutSubmenu->getSingleSubmenuItem($user, new TestComponent()));
	Assert::null($hidden->getSingleSubmenuItem($user, new TestComponent()));
});


test('zadna viditelna podpolozka = zadny odkaz', function () {
	$item = new NavbarMenuItem();
	$item->setupSubmenuItems(fn(NavbarSubmenu $submenu) => $submenu->addMenuItem(
		new NavbarSubmenuItem()->setLink('A:default')->setAclResource(new StringResource('a')),
	));

	Assert::null($item->getSingleSubmenuItem(new TestSecurityUser(), new TestComponent()));
});


test('bocni menu: jedina podpolozka je primy odkaz s popiskem a ikonou polozky', function () {
	$html = renderSideMenuItem(adminItem(), new TestSecurityUser());

	Assert::contains('href="/Profiles:default"', $html);
	Assert::contains('Sprava', $html);
	Assert::contains('fa-users-gear', $html);
	Assert::notContains('has-submenu', $html);
	Assert::notContains('Profily', $html);
});


test('bocni menu: s vic podpolozkami zustane rozbalovaci podmenu', function () {
	$html = renderSideMenuItem(adminItem(), new TestSecurityUser(['identities']));

	Assert::contains('has-submenu', $html);
	Assert::contains('href="/Profiles:default"', $html);
	Assert::contains('href="/Identities:default"', $html);
});


test('rychla lista a mobilni menu vedou polozku stejne jako bocni menu', function () {
	// Okno Menu rychle listy i mobilni menu vkladaji uzivatelske menu s identitou a n:href presenteru, proto se
	// hlida zdroj: odkaz musi jit na cil z getSingleSubmenuItem(), jinak by polozka zustala skupinou s jednou volbou.
	foreach (['@quickbarMenu.latte', '@mobileMenu.latte'] as $file) {
		$source = file_get_contents(__DIR__ . '/../src/UI/Presenters/' . $file);

		Assert::contains('{var $single = $menuItem->getSingleSubmenuItem($user, $presenter)}', $source, $file);
		Assert::contains('{if $menuItem->getLink() || $single}', $source, $file);
		Assert::contains('$presenter->link($target->getLink(), $target->getLinkArgs())', $source, $file);
	}
});


test('mobilni menu nekresli podmenu polozce, ktera vede rovnou na podpolozku', function () {
	$source = file_get_contents(__DIR__ . '/../src/UI/Presenters/@mobileMenu.latte');

	Assert::contains('{if $menuItem->getSubmenu() && !$menuItem->getSingleSubmenuItem($user, $presenter)}', $source);
});
