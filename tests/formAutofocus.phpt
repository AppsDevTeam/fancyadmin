<?php

declare(strict_types=1);

use ADT\DoctrineComponents\Entities\Entity;
use ADT\DoctrineForms\BaseForm;
use ADT\DoctrineForms\Form;
use ADT\FancyAdmin\UI\Components\Forms\BaseFormTrait;
use ADT\FancyAdmin\UI\Components\Forms\FormAutofocus;
use Doctrine\ORM\EntityManagerInterface;
use Tester\Assert;

/** Přepínač kurzoru v prvním poli (README, Fokus na první pole): formulář bez něj nese data-fa-autofocus="off" */

require __DIR__ . '/bootstrap.php';


class DefaultAutofocusForm extends BaseForm
{
	use BaseFormTrait;

	public ?FormAutofocus $autofocus = null;

	protected function getEntityClass(): ?string
	{
		return null;
	}

	protected function getEntityManager(): EntityManagerInterface
	{
		throw new LogicException('Test databázi nepotřebuje.');
	}

	/** Atribut formuláře nad uloženou entitou, nebo nad novou */
	public function attribute(bool $edit): ?string
	{
		if ($edit) {
			(new ReflectionProperty(BaseForm::class, 'entity'))->setValue($this, new class implements Entity {
				public function getId(): int
				{
					return 1;
				}

				public function isNew(): bool
				{
					return false;
				}
			});
		}
		$this->onAfterInitForm = [];
		$this->registerAutofocus();
		$form = new Form();
		($this->onAfterInitForm[0])($form);

		return $form->getElementPrototype()->getAttribute('data-fa-autofocus');
	}
}

class CustomAutofocusForm extends DefaultAutofocusForm
{
	protected function getAutofocus(): FormAutofocus
	{
		return $this->autofocus;
	}
}

function autofocusForm(FormAutofocus $autofocus): CustomAutofocusForm
{
	$form = new CustomAutofocusForm();
	$form->autofocus = $autofocus;

	return $form;
}


test('bez nastavení má kurzor nový i upravovaný záznam', function () {
	Assert::null((new DefaultAutofocusForm())->attribute(edit: false));
	Assert::null((new DefaultAutofocusForm())->attribute(edit: true));
});


test('NewOnly má kurzor jen u nového záznamu', function () {
	Assert::null(autofocusForm(FormAutofocus::NewOnly)->attribute(edit: false));
	Assert::same('off', autofocusForm(FormAutofocus::NewOnly)->attribute(edit: true));
});


test('Never nemá kurzor nikdy, Always vždy', function () {
	Assert::same('off', autofocusForm(FormAutofocus::Never)->attribute(edit: false));
	Assert::same('off', autofocusForm(FormAutofocus::Never)->attribute(edit: true));
	Assert::null(autofocusForm(FormAutofocus::Always)->attribute(edit: true));
});
