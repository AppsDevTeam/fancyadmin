<?php

declare(strict_types=1);

use ADT\FancyAdmin\DI\FancyAdminExtension;
use ADT\FancyAdmin\Model\Entities\Enums\AclResourceNameEnum;
use ADT\FancyAdmin\Model\Menu\StringResource;
use Contributte\Translation\DI\TranslationProviderInterface;
use Nette\DI\CompilerExtension;
use Nette\Schema\Processor;
use Nette\Schema\ValidationException;
use Tester\Assert;

/**
 * Konfiguracni schema rozsireni.
 *
 * Schema je smlouva mezi balickem a neonem projektu - vychozi hodnoty i povinne polozky
 * se tu uvadeji doslova, protoze jejich zmena je zmena rozhrani.
 */

require __DIR__ . '/bootstrap.php';


const REQUIRED_COLORS = [
	'backgroundColor' => '#ffffff',
	'dashboardAccentColor' => '#3366cc',
	'primaryColor' => '#3366cc',
	'primaryColorDark' => '#2952a3',
	'primaryColorDark20' => '#1f3d7a',
	'secondaryColor' => '#66cc33',
	'secondaryColorDark' => '#52a329',
	'secondaryColorDarker' => '#3d7a1f',
	'ternaryColor' => '#cccccc',
	'ternaryTextColor' => '#333333',
	'loginBackground' => '#000000',
	'loginInputTextColor' => '#ffffff',
	'loginBackgroundInput' => '#222222',
	'loginBackgroundInputFocus' => '#333333',
	'inputBorder' => '#cccccc',
	'inputFocusBorder' => '#3366cc',
	'inputFocusBackground' => '#f5f5f5',
];

function process(array $config = []): object
{
	return new Processor()->process(
		new FancyAdminExtension()->getConfigSchema(),
		$config + ['locksDir' => '/var/lock', 'colors' => REQUIRED_COLORS],
	);
}


test('rozsireni je bezne Nette rozsireni a poskytovatel prekladu', function () {
	$extension = new FancyAdminExtension();

	Assert::type(CompilerExtension::class, $extension);
	Assert::type(TranslationProviderInterface::class, $extension);
});


test('vychozi hodnoty konfigurace', function () {
	$config = process();

	Assert::null($config->project);
	Assert::null($config->projectName);
	Assert::null($config->adminHostPath);
	Assert::same(':PortalCustomer:Home:', $config->defaultCustomerRoute);
	Assert::same(':PortalBackoffice:Home:', $config->defaultBackofficeRoute);
	Assert::true($config->lostPasswordEnabled);
	Assert::false($config->hmr);
	Assert::null($config->context);
	Assert::same([], $config->jsComponentsConfig);
	Assert::null($config->faviconFileNamePng);
	Assert::null($config->faviconFileNameSvg);
	Assert::true($config->multiTenant);
	Assert::same('default', $config->radius);
	Assert::null($config->apiKeys->scopeEnum);
	Assert::null($config->apiKeys->pathPrefix);
	Assert::same('X-Api-Key', $config->apiKeys->header);
});


test('rezim zaobleni prijme jen znamou hodnotu', function () {
	foreach (['square', 'default', 'round'] as $radius) {
		Assert::same($radius, process(['radius' => $radius])->radius);
	}
	Assert::exception(fn() => process(['radius' => 'pill']), ValidationException::class);
});


test('vychozi ACL zdroje', function () {
	$config = process();

	Assert::same(AclResourceNameEnum::CUSTOMER_DASHBOARD, $config->customerAclResource);
	Assert::same(AclResourceNameEnum::BACKOFFICE_DASHBOARD, $config->backofficeAclResource);
	Assert::same(AclResourceNameEnum::FULL_DATA, $config->fullDataAclResource);
});


test('ACL zdroj jde prebit vlastnim objektem', function () {
	$resource = new StringResource('vlastni.dashboard');

	Assert::same($resource, process(['customerAclResource' => $resource])->customerAclResource);
});


test('ACL zdroj musi byt Resource, ne retezec', function () {
	Assert::exception(fn() => process(['customerAclResource' => 'customer.dashboard']), ValidationException::class);
});


test('ACL zdroj jde v neonu zapsat jako pripad enumu', function () {
	Assert::same(
		AclResourceNameEnum::FULL_DATA,
		process(['fullDataAclResource' => AclResourceNameEnum::class . '::FULL_DATA'])->fullDataAclResource,
	);
	Assert::exception(fn() => process(['fullDataAclResource' => AclResourceNameEnum::class . '::NEEXISTUJE']), ValidationException::class);
});


test('Keycloak je vypnuty, ale validace certifikatu zapnuta', function () {
	$config = process();

	Assert::false($config->keycloakEnabled);
	// Vypnout se smi jen pro lokalni vyvoj se self-signed certifikatem.
	Assert::true($config->keycloakVerifySsl);
});


test('passkeys jsou vypnute a rpId se odvozuje', function () {
	$config = process();

	Assert::false($config->passkeyEnabled);
	Assert::null($config->passkeyRpId);
	Assert::null($config->passkeyRpName);
});


test('allowlist hostu SSO je ve vychozim stavu prazdny', function () {
	// Fail-closed: projekt se SSO si hosty vypsat musi.
	Assert::same([], process()->ssoAllowedHosts);
	Assert::same(['auth.example.com', 'auth2.example.com'], process(['ssoAllowedHosts' => ['auth.example.com', 'auth2.example.com']])->ssoAllowedHosts);
});


test('allowlist prijme jen seznam retezcu', function () {
	Assert::exception(fn() => process(['ssoAllowedHosts' => 'auth.example.com']), ValidationException::class);
	Assert::exception(fn() => process(['ssoAllowedHosts' => [123]]), ValidationException::class);
	Assert::exception(fn() => process(['ssoAllowedHosts' => ['a' => 'auth.example.com']]), ValidationException::class);
});


test('adresar pro zamky je povinny', function () {
	// Bez nej by konzolove prikazy nemely kam psat zamky a spadly by az za behu.
	Assert::exception(
		fn() => new Processor()->process(new FancyAdminExtension()->getConfigSchema(), ['colors' => REQUIRED_COLORS]),
		ValidationException::class,
		"%A%'locksDir'%A%",
	);
});


test('barvy jsou povinne vsechny', function () {
	foreach (array_keys(REQUIRED_COLORS) as $color) {
		$colors = REQUIRED_COLORS;
		unset($colors[$color]);

		Assert::exception(
			fn() => new Processor()->process(new FancyAdminExtension()->getConfigSchema(), ['locksDir' => '/var/lock', 'colors' => $colors]),
			ValidationException::class,
			'%A%' . $color . '%A%',
			null,
			$color,
		);
	}
});


test('nepovinne barvy zustavaji prazdne', function () {
	$colors = process()->colors;

	Assert::null($colors->sidePanelItemColor);
	Assert::null($colors->textColor);
	Assert::null($colors->loginPageBackground);
	Assert::null($colors->loginPageTextColor);
});


test('nepovinne barvy jdou doplnit', function () {
	$colors = process(['colors' => REQUIRED_COLORS + ['textColor' => '#111111']])->colors;

	Assert::same('#111111', $colors->textColor);
});


test('tmave barvy jsou nepovinne a jdou doplnit', function () {
	$darkColors = process()->darkColors;

	Assert::null($darkColors->primaryColor);
	Assert::null($darkColors->textColor);

	$darkColors = process(['colors' => REQUIRED_COLORS, 'darkColors' => ['primaryColor' => '#A8789A']])->darkColors;

	Assert::same('#A8789A', $darkColors->primaryColor);
});


test('neznama polozka konfigurace se odmitne', function () {
	// Preklep v neonu se ma poznat pri kompilaci, ne tim, ze nastaveni tise nefunguje.
	Assert::exception(fn() => process(['neexistujiciVolba' => true]), ValidationException::class);
	Assert::exception(
		fn() => process(['colors' => REQUIRED_COLORS + ['neexistujiciBarva' => '#fff']]),
		ValidationException::class,
	);
});


test('logicke volby prijmou jen bool', function () {
	foreach (['lostPasswordEnabled', 'hmr', 'keycloakEnabled', 'keycloakVerifySsl', 'passkeyEnabled', 'multiTenant'] as $option) {
		Assert::exception(fn() => process([$option => 'ano']), ValidationException::class, null, null, $option);
	}
});


test('AI je ve vychozi konfiguraci vypnute', function () {
	$config = process();

	Assert::false($config->ai->enabled);
	Assert::same('aiChatProcessMessage', $config->ai->queueCallback);
	Assert::same(['secret', 'email', 'bank_account', 'phone', 'value'], array_keys($config->ai->piiLabels));
	// null = Tracy logger; LoggerInterface se neautowiruje (bral by SQL logger Doctrine)
	Assert::null($config->ai->logger);
	Assert::null($config->ai->apiKey);
	Assert::null($config->ai->apiKeyProvider);
	Assert::same([], $config->ai->excludedEntities);
	Assert::false($config->ai->mcp->enabled);
	Assert::null($config->ai->mcp->tokenClass);
	// skilly, služby projektu jen pro AI a sůl pohledů _anon jsou nepovinné
	Assert::null($config->ai->skillProvider);
	Assert::same([], $config->ai->services);
	Assert::null($config->ai->anonymizationSalt);
	// bez klíče nejde tajná konfigurace uložit ani přečíst
	Assert::null($config->secretKey);
});


test('klic AI jde misto retezce brat ze sluzby', function () {
	$config = process(['ai' => ['apiKeyProvider' => '@clinicApiKeyProvider']]);

	Assert::same('@clinicApiKeyProvider', $config->ai->apiKeyProvider);
});


test('z anonymizovaneho schematu se vychozi vyrazuji logy, sessions a jednorazove tokeny', function () {
	Assert::same([
		'ADT\\DoctrineLoggable\\Entity\\ChangeLog',
		'ADT\\DoctrineAuthenticator\\StorageEntity',
		'ADT\\DoctrineAuthenticator\\OTP\\OnetimeToken',
		'ADT\\DoctrineAuthenticator\\AuthLog',
		'ADT\\DoctrineAuthenticator\\LoginAttempt',
	], FancyAdminExtension::AI_DEFAULT_EXCLUDED_ENTITIES);
});
