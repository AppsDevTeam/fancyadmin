<?php

declare(strict_types=1);

use ADT\FancyAdmin\Model\Entities\Enums\AclResourceNameEnum;
use ADT\FancyAdmin\Model\Menu\StringResource;
use ADT\FancyAdmin\Model\Security\SecurityUser;
use ADT\FancyAdmin\Model\Entities\ApiKey;
use ADT\FancyAdmin\Tests\Fixtures\FancyAdminFactory;
use ADT\FancyAdmin\Tests\Fixtures\TestAclResource;
use ADT\FancyAdmin\Tests\Fixtures\TestAclRole;
use ADT\FancyAdmin\Tests\Fixtures\TestHttpResponse;
use ADT\FancyAdmin\Tests\Fixtures\TestIdentity;
use ADT\FancyAdmin\Tests\Fixtures\TestPasskeyService;
use ADT\FancyAdmin\Tests\Fixtures\TestSession;
use ADT\FancyAdmin\Tests\Fixtures\TestTranslator;
use ADT\FancyAdmin\UI\Presenters\AuthPresenterTrait;
use ADT\FancyAdmin\UI\Presenters\BasePresenterTrait;
use ADT\FancyAdmin\UI\Presenters\SecurityCheckAttribute;
use ADT\FancyAdmin\UI\Presenters\SecurityCheckSignalAttribute;
use Nette\Application\ForbiddenRequestException;
use Nette\Application\Request as AppRequest;
use Nette\Application\UI\Control;
use Nette\Application\UI\Form;
use Nette\Application\UI\Presenter;
use Nette\Http\Request;
use Nette\Http\UrlScript;
use Nette\Security\Authorizator;
use Nette\Security\IIdentity;
use Nette\Security\Resource;
use Nette\Security\User;
use Nette\Security\UserStorage;
use Tester\Assert;

/**
 * Celý požadavek přes Presenter::run(), jak ho popsal bezpečnostní audit (ASVS 5.0 V8.2.1, V8.3.1): uživatel
 * smí na stránku seznamu, panel úprav mu otevírací signál nepustí, a přesto pošle formulář panelu
 * (`do=sidePanel-form-submit`). Musí skončit 403 a formulář se nesmí zpracovat.
 */

require __DIR__ . '/bootstrap.php';

const PAGE_RESOURCE = 'portal.locations';
const EDIT_RESOURCE = 'portal.locations.edit';
const CSRF_TOKEN = 'token-relace';

final class SessionUserStorage implements UserStorage
{
	public function __construct(private IIdentity $identity)
	{
	}

	public function saveAuthentication(IIdentity $identity): void
	{
	}

	public function clearAuthentication(bool $clearIdentity): void
	{
	}

	public function getState(): array
	{
		return [true, $this->identity, null];
	}

	public function setExpiration(?string $expire, bool $clearIdentity): void
	{
	}
}

final class PanelUser extends User implements SecurityUser
{
	public function __construct(TestIdentity $identity)
	{
		parent::__construct(new SessionUserStorage($identity));
	}

	public function isAllowed(mixed $resource = Authorizator::All, mixed $privilege = Authorizator::All): bool
	{
		return $this->getIdentity()->isAllowed($resource instanceof Resource ? $resource : new StringResource($resource));
	}

	public function isAllowedFullDataAclResource(): bool
	{
		return false;
	}

	public function isAllowedBackoffice(): bool
	{
		return $this->isAllowed(AclResourceNameEnum::BACKOFFICE_DASHBOARD->value);
	}

	public function isMultiTenant(): bool
	{
		return false;
	}

	public function canSelectAccount(): bool
	{
		return false;
	}

	public function isAdmin(): bool
	{
		return false;
	}

	public function setApiKey(?ApiKey $apiKey): void
	{
	}

	public function getApiKey(): ?ApiKey
	{
		return null;
	}

	public function login(string|IIdentity $username, ?string $password = null, ?string $context = null, array $metadata = []): void
	{
	}
}

abstract class LocationsBasePresenter extends Presenter
{
	use BasePresenterTrait;
}

final class LocationsPresenter extends LocationsBasePresenter
{
	use AuthPresenterTrait;

	public ?string $saved = null;

	public function actionDefault(): void
	{
	}

	#[SecurityCheckAttribute(new StringResource(EDIT_RESOURCE))]
	public function handleEdit(int $id): void
	{
	}

	#[SecurityCheckSignalAttribute('edit')]
	public function createComponentSidePanel(): LocationSidePanel
	{
		return new LocationSidePanel();
	}
}

final class LocationSidePanel extends Control
{
	protected function createComponentForm(): Form
	{
		$form = new Form();
		$form->addText('name');
		$form->onSuccess[] = function (Form $form, array $values): void {
			$presenter = $form->getPresenter();
			$presenter->saved = $values['name'];
			$presenter->terminate();
		};

		return $form;
	}
}

function submitPanelForm(TestAclRole $role): LocationsPresenter
{
	$operator = $role->allowResource(new TestAclResource(AclResourceNameEnum::BACKOFFICE_DASHBOARD->value))
		->allowResource(new TestAclResource(PAGE_RESOURCE));
	$identity = new TestIdentity()->addRole($operator);

	$session = new TestSession();
	$session->getSection('signalCsrf')->set('token', CSRF_TOKEN);

	$presenter = new LocationsPresenter();
	$presenter->injectPrimary(
		new Request(new UrlScript('https://example.com/portal/locations?do=sidePanel-form-submit&editId=5'), post: ['name' => 'Sklad', '_sec' => CSRF_TOKEN], cookies: ['_nss' => '1', '_sec' => CSRF_TOKEN], method: 'POST'),
		new TestHttpResponse(),
		session: $session,
	);
	$fancyAdmin = FancyAdminFactory::create(['multiTenant' => false]);
	new ReflectionProperty(LocationsPresenter::class, '_fancyAdmin')->setValue($presenter, $fancyAdmin);
	new ReflectionProperty(LocationsPresenter::class, '_passkeyService')->setValue($presenter, new TestPasskeyService($fancyAdmin, new TestTranslator(), $session));
	new ReflectionProperty(LocationsPresenter::class, '_securityUser')->setValue($presenter, new PanelUser($identity));
	$presenter->autoCanonicalize = false;

	$presenter->run(new AppRequest('Portal:Locations', 'POST', ['action' => 'default', 'do' => 'sidePanel-form-submit', 'editId' => 5], ['name' => 'Sklad', '_sec' => CSRF_TOKEN]));

	return $presenter;
}

test('uzivatel se strankou, ale bez prava otevrit panel, formular panelu neodesle', function () {
	$presenter = null;
	Assert::exception(
		function () use (&$presenter) {
			$presenter = submitPanelForm(new TestAclRole('operator'));
		},
		ForbiddenRequestException::class,
	);
});

test('uzivatel s pravem otevrit panel formular odesle', function () {
	$presenter = submitPanelForm(new TestAclRole('spravce')->allowResource(new TestAclResource(EDIT_RESOURCE)));

	Assert::same('Sklad', $presenter->saved);
});
