<?php

declare(strict_types=1);

use ADT\FancyAdmin\Model\Entities\ApiKey;
use ADT\FancyAdmin\Model\Menu\StringResource;
use ADT\FancyAdmin\Model\Security\SecurityUser;
use ADT\FancyAdmin\UI\Presenters\AuthPresenterTrait;
use ADT\FancyAdmin\UI\Presenters\BasePresenterTrait;
use ADT\FancyAdmin\UI\Components\Controls\SidePanel\SidePanelControl;
use ADT\FancyAdmin\UI\Presenters\NoSecurityCheckAttribute;
use ADT\FancyAdmin\UI\Presenters\SecurityCheckAttribute;
use ADT\FancyAdmin\UI\Presenters\SecurityCheckSignalAttribute;
use ADT\FancyAdmin\UI\Presenters\SidePanelSecurity;
use Nette\Application\ForbiddenRequestException;
use Nette\Application\UI\Component;
use Nette\Application\UI\Control;
use Nette\Application\UI\Presenter;
use Nette\Security\Authorizator;
use Nette\Security\IIdentity;
use Nette\Security\Resource;
use Nette\Security\User;
use Tester\Assert;

/**
 * AuthPresenterTrait::validateSecurityAttributes() - #[SecurityCheckAttribute] na action/render/handle metodach,
 * AuthPresenterTrait::createComponent() - na createComponent metodach a povinny atribut panelu zprava.
 */

require __DIR__ . '/bootstrap.php';

final class AllowedResourcesUser extends User implements SecurityUser
{
	/** @param list<string> $allowed */
	public function __construct(private array $allowed)
	{
	}

	public function isAllowed(mixed $resource = Authorizator::All, mixed $privilege = Authorizator::All): bool
	{
		return in_array($resource instanceof Resource ? $resource->getResourceId() : $resource, $this->allowed, true);
	}

	public function isAllowedFullDataAclResource(): bool
	{
		return false;
	}

	public function isAllowedBackoffice(): bool
	{
		return true;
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

abstract class SecuredBasePresenter extends Presenter
{
	use BasePresenterTrait;
}

/**
 * Presenter s AuthPresenterTrait bez DI. Uzivatel portalu se podstrci do `_securityUser`, uzivatel
 * z getUser() (u projektu s webem zakaznik) do privatni property Presenteru.
 */
final class SecuredPresenter extends SecuredBasePresenter
{
	use AuthPresenterTrait;

	/**
	 * @param list<string> $allowed prava uzivatele portalu
	 * @param list<string> $presenterUserAllowed prava uzivatele z getUser()
	 */
	public static function create(string $action, array $allowed = [], array $presenterUserAllowed = []): self
	{
		$presenter = new self();
		$presenter->changeAction($action);
		new ReflectionProperty(self::class, '_securityUser')->setValue($presenter, new AllowedResourcesUser($allowed));
		new ReflectionProperty(Presenter::class, 'user')->setValue($presenter, new AllowedResourcesUser($presenterUserAllowed));

		return $presenter;
	}

	public function validate(ReflectionClass|ReflectionMethod $element): bool
	{
		return $this->validateSecurityAttributes($element);
	}

	#[SecurityCheckAttribute(new StringResource('admin.orders'))]
	public function actionOrders(): void
	{
	}

	public function renderOrders(): void
	{
	}

	public function actionPlain(): void
	{
	}

	public function renderEmails(): void
	{
	}

	#[SecurityCheckAttribute(new StringResource('admin.exports'))]
	public function renderExport(): void
	{
	}

	#[SecurityCheckAttribute(new StringResource('admin.delete'))]
	public function handleDelete(): void
	{
	}

	#[SecurityCheckAttribute(new StringResource('admin.warehouse'))]
	#[SecurityCheckAttribute(new StringResource('warehouse.warehouses'))]
	public function actionWarehouses(): void
	{
	}

	/**
	 * Signal, ktery prave bezi, a parametry presenteru (jako po prijeti pozadavku).
	 *
	 * @param array<string, mixed> $params
	 */
	public function withSignal(?string $receiver, ?string $signal, array $params = []): self
	{
		new ReflectionProperty(Presenter::class, 'signalReceiver')->setValue($this, (string) $receiver);
		new ReflectionProperty(Presenter::class, 'signal')->setValue($this, $signal);
		new ReflectionProperty(Component::class, 'params')->setValue($this, $params);

		return $this;
	}

	#[SecurityCheckAttribute(new StringResource('admin.reports'))]
	public function createComponentReport(): Control
	{
		return new TestControl();
	}

	public function createComponentPlainSidePanel(): Control
	{
		return new TestControl();
	}

	public function createComponentTaskForm(): SidePanelControl
	{
		throw new LogicException('Panel bez atributu se nema vytvorit');
	}

	#[SecurityCheckSignalAttribute('edit', newSignal: 'new')]
	public function createComponentSidePanel(): Control
	{
		return new TestControl();
	}

	#[SecurityCheckSignalAttribute('editTask')]
	public function createComponentTaskSidePanel(): Control
	{
		return new TestControl();
	}

	#[SecurityCheckAttribute(new StringResource('admin.tasks'))]
	public function createComponentNoteSidePanel(): Control
	{
		return new TestControl();
	}

	#[NoSecurityCheckAttribute]
	public function createComponentProfileSidePanel(): Control
	{
		return new TestControl();
	}

	#[SecurityCheckSignalAttribute('edit', newSignal: 'missing')]
	public function createComponentImportSidePanel(): Control
	{
		return new TestControl();
	}

	public function createComponentGrid(): Control
	{
		return new SecuredControl();
	}

	public function checkSignal(): void
	{
		$this->validateComponentSignal();
	}

	#[SecurityCheckAttribute(new StringResource('admin.edit'))]
	public function handleEdit(): void
	{
	}

	#[SecurityCheckAttribute(new StringResource('admin.new'))]
	public function handleNew(): void
	{
	}

	#[SecurityCheckAttribute(new StringResource('admin.tasks'))]
	public function handleEditTask(): void
	{
	}
}

final class TestControl extends Control
{
}

final class SecuredControl extends Control
{
	#[SecurityCheckAttribute(new StringResource('admin.delete'))]
	public function handleDelete(): void
	{
	}

	public function handlePage(): void
	{
	}

	#[SecurityCheckAttribute(new StringResource('admin.reports'))]
	public function createComponentDetail(): Control
	{
		return new SecuredControl();
	}

	public function createComponentList(): Control
	{
		return new SecuredControl();
	}
}

test('akce jen s render metodou nespadne a atribut nema', function () {
	$presenter = SecuredPresenter::create('emails');

	Assert::false($presenter->validate(new ReflectionClass(SecuredPresenter::class)));
	Assert::false($presenter->validate(new ReflectionMethod(SecuredPresenter::class, 'renderEmails')));
});

test('akce bez action i render metody nespadne', function () {
	Assert::false(SecuredPresenter::create('missing')->validate(new ReflectionClass(SecuredPresenter::class)));
});

test('atribut na action metode se kontroluje', function () {
	Assert::true(SecuredPresenter::create('orders', ['admin.orders'])->validate(new ReflectionClass(SecuredPresenter::class)));

	Assert::exception(
		fn() => SecuredPresenter::create('orders')->validate(new ReflectionClass(SecuredPresenter::class)),
		ForbiddenRequestException::class,
	);
});

test('action metoda bez atributu nic nenajde', function () {
	Assert::false(SecuredPresenter::create('plain')->validate(new ReflectionClass(SecuredPresenter::class)));
});

test('akce bez action metody bere atribut z render metody', function () {
	Assert::true(SecuredPresenter::create('export', ['admin.exports'])->validate(new ReflectionClass(SecuredPresenter::class)));

	Assert::exception(
		fn() => SecuredPresenter::create('export')->validate(new ReflectionClass(SecuredPresenter::class)),
		ForbiddenRequestException::class,
	);
});

test('signal kontroluje svuj atribut i u akce bez action metody', function () {
	$handle = new ReflectionMethod(SecuredPresenter::class, 'handleDelete');

	Assert::false(SecuredPresenter::create('emails', ['admin.delete'])->validate($handle));

	Assert::exception(
		fn() => SecuredPresenter::create('emails')->validate($handle),
		ForbiddenRequestException::class,
	);
});

// Projekt s webem dava presenteru pres getUser() zakaznika, prava administrace se ptaji uzivatele portalu
test('prava kontroluje uzivatel portalu, ne uzivatel z getUser()', function () {
	$attributeOn = new ReflectionClass(SecuredPresenter::class);

	Assert::true(SecuredPresenter::create('orders', allowed: ['admin.orders'], presenterUserAllowed: [])->validate($attributeOn));

	Assert::exception(
		fn() => SecuredPresenter::create('orders', allowed: [], presenterUserAllowed: ['admin.orders'])->validate($attributeOn),
		ForbiddenRequestException::class,
	);
});

test('akce s vic atributy vyzaduje vsechna prava', function () {
	$presenter = new ReflectionClass(SecuredPresenter::class);

	Assert::true(SecuredPresenter::create('warehouses', ['admin.warehouse', 'warehouse.warehouses'])->validate($presenter));

	foreach ([['admin.warehouse'], ['warehouse.warehouses']] as $allowed) {
		Assert::exception(
			fn() => SecuredPresenter::create('warehouses', $allowed)->validate($presenter),
			ForbiddenRequestException::class,
		);
	}
});

test('komponenta s atributem na createComponent metode vyzaduje pravo', function () {
	Assert::type(TestControl::class, SecuredPresenter::create('plain', ['admin.reports'])->getComponent('report'));

	Assert::exception(
		fn() => SecuredPresenter::create('plain')->getComponent('report'),
		ForbiddenRequestException::class,
	);
});

test('panel zprava bez atributu spadne, i kdyz se jmenuje jinak a vraci SidePanelControl', function () {
	Assert::exception(
		fn() => SecuredPresenter::create('plain', ['admin.edit'])->withSignal(null, null)->getComponent('plainSidePanel'),
		LogicException::class,
		'%a%createComponentPlainSidePanel() nemá atribut s právem%a%',
	);
	Assert::exception(
		fn() => SecuredPresenter::create('plain')->withSignal('taskForm-form', 'submit')->getComponent('taskForm'),
		LogicException::class,
		'%a%createComponentTaskForm() nemá atribut s právem%a%',
	);
});

test('panel se signalem: odeslani formulare overi signal, ktery panel otevira', function () {
	// s editId uprava (handleEdit), bez nej novy zaznam (handleNew)
	Assert::type(TestControl::class, SecuredPresenter::create('plain', ['admin.edit'])->withSignal('sidePanel-form', 'submit', ['editId' => 5])->getComponent('sidePanel'));
	Assert::type(TestControl::class, SecuredPresenter::create('plain', ['admin.new'])->withSignal('sidePanel-form', 'submit')->getComponent('sidePanel'));

	Assert::exception(
		fn() => SecuredPresenter::create('plain', ['admin.new'])->withSignal('sidePanel-form', 'submit', ['editId' => 5])->getComponent('sidePanel'),
		ForbiddenRequestException::class,
	);
	Assert::exception(
		fn() => SecuredPresenter::create('plain', ['admin.edit'])->withSignal('sidePanel-form', 'submit')->getComponent('sidePanel'),
		ForbiddenRequestException::class,
	);
});

test('panel vytvoreny mimo signal do panelu signal neoveruje', function () {
	// vykresleni stranky, signal presenteru (handleEdit si pravo overil sam) ani signal jine komponenty
	Assert::type(TestControl::class, SecuredPresenter::create('plain')->withSignal(null, null)->getComponent('sidePanel'));
	Assert::type(TestControl::class, SecuredPresenter::create('plain')->withSignal('', 'edit')->getComponent('sidePanel'));
	Assert::type(TestControl::class, SecuredPresenter::create('plain')->withSignal('sidePanelOther', 'submit')->getComponent('sidePanel'));
});

test('bez newSignal plati pro novy zaznam stejny signal jako pro upravu', function () {
	Assert::type(TestControl::class, SecuredPresenter::create('plain', ['admin.tasks'])->withSignal('taskSidePanel-form', 'submit', ['editId' => 5])->getComponent('taskSidePanel'));
	Assert::type(TestControl::class, SecuredPresenter::create('plain', ['admin.tasks'])->withSignal('taskSidePanel-form', 'submit')->getComponent('taskSidePanel'));

	Assert::exception(
		fn() => SecuredPresenter::create('plain')->withSignal('taskSidePanel-form', 'submit')->getComponent('taskSidePanel'),
		ForbiddenRequestException::class,
	);
});

test('signal, ktery neexistuje, panel neotevre a formular neodesle nikdo', function () {
	Assert::type(TestControl::class, SecuredPresenter::create('plain', ['admin.edit'])->withSignal('importSidePanel-form', 'submit', ['editId' => 5])->getComponent('importSidePanel'));

	Assert::exception(
		fn() => SecuredPresenter::create('plain', ['admin.edit', 'admin.new'])->withSignal('importSidePanel-form', 'submit')->getComponent('importSidePanel'),
		ForbiddenRequestException::class,
	);
});

test('panel s atributem na createComponent metode overi atribut', function () {
	Assert::type(TestControl::class, SecuredPresenter::create('plain', ['admin.tasks'])->withSignal('noteSidePanel-form', 'submit', ['editId' => 5])->getComponent('noteSidePanel'));

	Assert::exception(
		fn() => SecuredPresenter::create('plain', ['admin.edit'])->withSignal('noteSidePanel-form', 'submit', ['editId' => 5])->getComponent('noteSidePanel'),
		ForbiddenRequestException::class,
	);
});

test('panel s NoSecurityCheckAttribute nevyzaduje nic navic k pravu stranky', function () {
	Assert::type(TestControl::class, SecuredPresenter::create('plain')->withSignal('profileSidePanel-form', 'submit', ['editId' => 5])->getComponent('profileSidePanel'));
});

test('signal komponenty overi atribut jeji handle metody', function () {
	SecuredPresenter::create('plain', ['admin.delete'])->withSignal('grid', 'delete')->checkSignal();
	SecuredPresenter::create('plain')->withSignal('grid', 'page')->checkSignal();
	SecuredPresenter::create('plain', ['admin.delete'])->withSignal('grid-list', 'delete')->checkSignal();
	Assert::true(true);

	Assert::exception(
		fn() => SecuredPresenter::create('plain')->withSignal('grid', 'delete')->checkSignal(),
		ForbiddenRequestException::class,
	);
	Assert::exception(
		fn() => SecuredPresenter::create('plain')->withSignal('grid-list', 'delete')->checkSignal(),
		ForbiddenRequestException::class,
	);
});

test('signal vnorene komponenty overi createComponent metody po ceste', function () {
	SecuredPresenter::create('plain', ['admin.reports'])->withSignal('grid-detail', 'page')->checkSignal();
	SecuredPresenter::create('plain', ['admin.reports'])->withSignal('grid-detail-list', 'page')->checkSignal();
	Assert::true(true);

	Assert::exception(
		fn() => SecuredPresenter::create('plain')->withSignal('grid-detail', 'page')->checkSignal(),
		ForbiddenRequestException::class,
	);
	Assert::exception(
		fn() => SecuredPresenter::create('plain')->withSignal('grid-detail-list', 'page')->checkSignal(),
		ForbiddenRequestException::class,
	);
});

test('signal presenteru a neexistujici komponenta se tu neoveruji', function () {
	// signal presenteru overi checkRequirements(), neznameho prijemce odmitne Nette (BadSignalException)
	SecuredPresenter::create('plain')->withSignal('', 'delete')->checkSignal();
	SecuredPresenter::create('plain')->withSignal('missing-form', 'submit')->checkSignal();
	Assert::true(true);
});

test('processSignal() overi signal komponenty driv, nez ho preda Nette', function () {
	Assert::exception(
		fn() => SecuredPresenter::create('plain')->withSignal('grid', 'delete')->processSignal(),
		ForbiddenRequestException::class,
	);
});

test('findUnsecuredPanels() najde panely bez atributu, presenter bez AuthPresenterTrait preskoci', function () {
	Assert::same(
		[
			SecuredPresenter::class . '::createComponentPlainSidePanel()',
			SecuredPresenter::class . '::createComponentTaskForm()',
		],
		SidePanelSecurity::findUnsecuredPanels([SecuredPresenter::class, SecuredBasePresenter::class]),
	);
});
