<?php

declare(strict_types=1);

use ADT\FancyAdmin\Model\Menu\StringResource;
use ADT\FancyAdmin\Model\Security\SecurityUser;
use ADT\FancyAdmin\UI\Presenters\AuthPresenterTrait;
use ADT\FancyAdmin\UI\Presenters\BasePresenterTrait;
use ADT\FancyAdmin\UI\Presenters\SecurityCheckAttribute;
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
 * AuthPresenterTrait::createComponent() - #[SecurityCheckAttribute] na createComponent metodach a signal,
 * ktery otevira panel zprava (formular panelu se odesila signalem komponenty).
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

	public function login(string|IIdentity $username, ?string $password = null, ?string $context = null, array $metadata = []): void
	{
	}
}

abstract class SecuredBasePresenter extends Presenter
{
	use BasePresenterTrait;
}

final class SecuredPresenter extends SecuredBasePresenter
{
	use AuthPresenterTrait;

	/**
	 * @param list<string> $allowed prava uzivatele
	 * @param array<string, mixed> $params parametry presenteru
	 */
	public static function create(array $allowed = [], ?string $receiver = null, ?string $signal = null, array $params = []): self
	{
		$presenter = new self();
		new ReflectionProperty(Presenter::class, 'user')->setValue($presenter, new AllowedResourcesUser($allowed));
		new ReflectionProperty(Presenter::class, 'signalReceiver')->setValue($presenter, (string) $receiver);
		new ReflectionProperty(Presenter::class, 'signal')->setValue($presenter, $signal);
		new ReflectionProperty(Component::class, 'params')->setValue($presenter, $params);

		return $presenter;
	}

	#[SecurityCheckAttribute(new StringResource('admin.reports'))]
	public function createComponentReport(): Control
	{
		return new TestControl();
	}

	public function createComponentSidePanel(): Control
	{
		return new TestControl();
	}

	public function createComponentTaskSidePanel(): Control
	{
		return new TestControl();
	}

	#[SecurityCheckAttribute(new StringResource('admin.tasks'))]
	public function createComponentNoteSidePanel(): Control
	{
		return new TestControl();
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

test('komponenta s atributem na createComponent metode vyzaduje pravo', function () {
	Assert::type(TestControl::class, SecuredPresenter::create(['admin.reports'])->getComponent('report'));

	Assert::exception(
		fn() => SecuredPresenter::create()->getComponent('report'),
		ForbiddenRequestException::class,
	);
});

test('vychozi panel zprava: odeslani formulare overi signal, ktery panel otevira', function () {
	// s editId uprava (handleEdit), bez nej novy zaznam (handleNew)
	Assert::type(TestControl::class, SecuredPresenter::create(['admin.edit'], 'sidePanel-form', 'submit', ['editId' => 5])->getComponent('sidePanel'));
	Assert::type(TestControl::class, SecuredPresenter::create(['admin.new'], 'sidePanel-form', 'submit')->getComponent('sidePanel'));

	Assert::exception(
		fn() => SecuredPresenter::create(['admin.new'], 'sidePanel-form', 'submit', ['editId' => 5])->getComponent('sidePanel'),
		ForbiddenRequestException::class,
	);
	Assert::exception(
		fn() => SecuredPresenter::create(['admin.edit'], 'sidePanel-form', 'submit')->getComponent('sidePanel'),
		ForbiddenRequestException::class,
	);
});

test('panel vytvoreny mimo signal do panelu se neoveruje', function () {
	// vykresleni stranky, signal presenteru (handleEdit si pravo overil sam) ani signal jine komponenty
	Assert::type(TestControl::class, SecuredPresenter::create()->getComponent('sidePanel'));
	Assert::type(TestControl::class, SecuredPresenter::create([], '', 'edit')->getComponent('sidePanel'));
	Assert::type(TestControl::class, SecuredPresenter::create([], 'sidePanelOther', 'submit')->getComponent('sidePanel'));
});

test('pojmenovany panel overi handleEdit<X>, chybejici handleNew<X> nic nevyzaduje', function () {
	Assert::type(TestControl::class, SecuredPresenter::create(['admin.tasks'], 'taskSidePanel-form', 'submit', ['editId' => 5])->getComponent('taskSidePanel'));
	Assert::type(TestControl::class, SecuredPresenter::create([], 'taskSidePanel-form', 'submit')->getComponent('taskSidePanel'));

	Assert::exception(
		fn() => SecuredPresenter::create([], 'taskSidePanel-form', 'submit', ['editId' => 5])->getComponent('taskSidePanel'),
		ForbiddenRequestException::class,
	);
});

test('panel s atributem na createComponent metode overi jen atribut', function () {
	// handleEditNote neexistuje, pravo panelu urcuje atribut - bez nej by se neoverilo nic
	Assert::type(TestControl::class, SecuredPresenter::create(['admin.tasks'], 'noteSidePanel-form', 'submit', ['editId' => 5])->getComponent('noteSidePanel'));

	Assert::exception(
		fn() => SecuredPresenter::create(['admin.edit'], 'noteSidePanel-form', 'submit', ['editId' => 5])->getComponent('noteSidePanel'),
		ForbiddenRequestException::class,
	);
});
