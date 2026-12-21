<?php

declare(strict_types=1);

use ADT\DoctrineAuthenticator\LoginThrottleStatus;
use ADT\FancyAdmin\Model\Security\Authenticator;
use ADT\FancyAdmin\Model\Security\TrustedDevice;
use ADT\FancyAdmin\Tests\Fixtures\FancyAdminFactory;
use ADT\FancyAdmin\Tests\Fixtures\TestHttpResponse;
use ADT\FancyAdmin\Tests\Fixtures\TestTemplate;
use ADT\FancyAdmin\Tests\Fixtures\TestTranslator;
use ADT\FancyAdmin\UI\Components\Forms\SignIn\SignInButton;
use ADT\FancyAdmin\UI\Components\Forms\SignIn\SignInFormTrait;
use ADT\Forms\Controls\PasswordRevealInput;
use ADT\Forms\Form;
use Nette\Application\UI\Control;
use Nette\Http\Request;
use Nette\Http\UrlScript;
use Nette\Security\AuthenticationException;
use Nette\Security\IIdentity;
use Tester\Assert;

/**
 * Prihlasovaci formular - rozlozeni sekci a dalsi tlacitka pod formularem.
 *
 * Projekty si driv kvuli tlacitku externiho prihlaseni (T-Mobile SSO) delaly vlastni sablonu
 * prihlasovaci stranky. Hacek getSignInButtons() to resi bez ni, tlacitka se vykresli
 * v sekci formulare se stejnymi mezerami jako prihlaseni klicem.
 */

require __DIR__ . '/bootstrap.php';

// V aplikaci to dela FancyAdminExtension pri inicializaci kontejneru
PasswordRevealInput::register();


class DefaultSignInForm extends Control
{
	use SignInFormTrait;

	public function __construct(bool $passkeyEnabled = false)
	{
		$this->_fancyAdmin = FancyAdminFactory::create(['passkeyEnabled' => $passkeyEnabled]);
		// getTemplate() je finalni, sablona se bez presenteru da podstrcit jen do property
		new ReflectionProperty(Control::class, 'template')->setValue($this, new TestTemplate());
	}
}


class SignInFormWithButtons extends DefaultSignInForm
{
	/** @var list<SignInButton> */
	public array $buttons = [];

	protected function getSignInButtons(): array
	{
		return $this->buttons;
	}
}


/** @return array<string, ADT\Forms\Section> */
function sectionsByName(Form $form): array
{
	$sections = [];
	foreach ($form->getSections() as $_section) {
		$sections[$_section->getName()] = $_section;
	}

	return $sections;
}


function initForm(DefaultSignInForm $control): Form
{
	$form = new Form();
	$control->initForm($form);

	return $form;
}


test('tlacitko drzi popisek, cil odkazu, parametry i ikonku', function () {
	$button = new SignInButton('app.sso.loginButton', ':Portal:Sso:in', ['backlink' => 'abc'], 'fa-solid fa-mobile');

	Assert::same('app.sso.loginButton', $button->label);
	Assert::same(':Portal:Sso:in', $button->destination);
	Assert::same(['backlink' => 'abc'], $button->args);
	Assert::same('fa-solid fa-mobile', $button->icon);
});


test('tlacitko je bez parametru a bez ikonky, pokud je projekt neuvede', function () {
	$button = new SignInButton('app.sso.loginButton', ':Portal:Sso:in');

	Assert::same([], $button->args);
	Assert::null($button->icon);
});


test('balicek sam zadna dalsi tlacitka nepridava', function () {
	$control = new DefaultSignInForm();
	$form = initForm($control);

	Assert::same([], new ReflectionMethod($control, 'getSignInButtons')->invoke($control));
	Assert::false(isset(sectionsByName($form)['signInButtons']));
	Assert::same([], $control->getTemplate()->signInButtons);
});


test('tlacitka z projektu dostanou vlastni sekci a jdou do sablony', function () {
	$control = new SignInFormWithButtons();
	$control->buttons = [
		new SignInButton('app.sso.first', ':Portal:First:in'),
		new SignInButton('app.sso.second', ':Portal:Second:in'),
	];
	$form = initForm($control);

	Assert::true(isset(sectionsByName($form)['signInButtons']));
	Assert::same($control->buttons, $control->getTemplate()->signInButtons);
});


test('tlacitka jsou az za odeslanim formulare i za prihlasenim klicem', function () {
	// Sekce bez prvku se vykresli za prvkem, ktery byl ve formulari pridany pred ni
	$control = new SignInFormWithButtons(passkeyEnabled: true);
	$control->buttons = [new SignInButton('app.sso.loginButton', ':Portal:Sso:in')];
	$form = initForm($control);

	$names = array_keys(sectionsByName($form));

	Assert::true(array_search('passkey', $names, true) < array_search('signInButtons', $names, true));
	Assert::same('submit', array_key_last(iterator_to_array($form->getComponents())));
});


test('odkaz na zapomenute heslo je v sekci s inputy hned pod heslem', function () {
	// Mimo inputsWrap ho od hesla oddeloval gap formulare a projekty ho vracely zapornym marginem
	$form = initForm(new DefaultSignInForm());
	$sections = sectionsByName($form);

	Assert::true(isset($sections['lostPassword']));
	Assert::contains($sections['inputsWrap'], $sections['lostPassword']->getAncestorSections());
});


final class RejectingSignInAuthenticator implements Authenticator
{
	public ?array $authenticateMetadata = null;

	public ?array $statusMetadata = null;

	public function findIdentity(string $identifier, ?string $context = null, array $metadata = []): ?IIdentity
	{
		return null;
	}

	public function authenticate(string $username, ?string $password = null, ?string $context = null, array $metadata = []): IIdentity
	{
		$this->authenticateMetadata = $metadata;
		throw new AuthenticationException();
	}

	public function getLoginThrottleStatus(string $username, array $metadata = []): LoginThrottleStatus
	{
		$this->statusMetadata = $metadata;
		return new LoginThrottleStatus(2, false, null);
	}

	public function unlockAccount(string $username): void
	{
	}

	public function isAccountLocked(string $username): bool
	{
		return false;
	}

	public function clearIdentity(int|string|null $objectId = null, array $metadata = []): void
	{
	}

	public function getActiveSessions(string $objectId): array
	{
		return [];
	}

	public function clearSession(int $sessionId): void
	{
	}

	public function getCurrentSessionId(): ?int
	{
		return null;
	}
}


class TrustedDeviceSignInForm extends DefaultSignInForm
{
	public function __construct(RejectingSignInAuthenticator $authenticator, TrustedDevice $trustedDevice)
	{
		parent::__construct();
		$this->_authenticator = $authenticator;
		$this->_trustedDevice = $trustedDevice;
		$this->_translator = new TestTranslator();
	}
}


test('zapamatovane zarizeni jde do prihlaseni i do zbyvajicich pokusu, neuspech ho neulozi', function () {
	$secret = str_repeat('ab', 32);
	$response = new TestHttpResponse();
	$trustedDevice = new TrustedDevice(
		new Request(new UrlScript('https://admin.example.com/sign/in'), cookies: ['fancyadmin_device' => $secret]),
		$response,
		enabled: true,
	);
	$authenticator = new RejectingSignInAuthenticator();
	$control = new TrustedDeviceSignInForm($authenticator, $trustedDevice);
	$form = initForm($control);

	$control->validateForm(['email' => 'novak@example.com', 'password' => 'spatne'], $form);

	$expected = [TrustedDevice::METADATA_KEY => hash('sha256', $secret)];
	Assert::same($expected, $authenticator->authenticateMetadata);
	Assert::same($expected, $authenticator->statusMetadata);
	Assert::same([], $response->cookies);
	Assert::same(['fcadmin.appGeneral.exceptions.wrongCredentialsAttemptsLeft'], $form->getErrors());
});
