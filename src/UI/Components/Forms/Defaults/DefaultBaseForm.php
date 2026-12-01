<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\UI\Components\Forms\Defaults;

use ADT\DoctrineForms\Form;
use ADT\FancyAdmin\UI\Components\Forms\BaseForm;
use ADT\FancyAdmin\UI\Components\Forms\BaseFormTrait;
use ADT\DoctrineComponents\EntityManager;
use Kdyby\Autowired\AutowireComponentFactories;
use Kdyby\Autowired\AutowireProperties;
use Nette\Localization\Translator;

/**
 * Základ výchozích formulářů balíčku, které DI rozšíření zaregistruje, když projekt vlastní
 * formulář (továrnu) nemá.
 */
abstract class DefaultBaseForm extends \ADT\DoctrineForms\BaseForm implements BaseForm
{
	use AutowireProperties;
	use AutowireComponentFactories;
	use BaseFormTrait {
		createComponentForm as private createComponentFormTrait;
	}

	protected function getEntityManager(): EntityManager
	{
		return $this->_em;
	}

	/**
	 * Traity formulářů (AiMcpToken, ApiKey, Passkey, Tablet, PasswordPolicyValidation) překládají přes
	 * getTranslator() - projektové formuláře ho mají ze svého základu, výchozí tady.
	 */
	protected function getTranslator(): Translator
	{
		return $this->_translator;
	}

	protected function createComponentForm(): Form
	{
		$form = $this->createComponentFormTrait();
		$form->setRenderer(new SubmitFormRenderer($form));
		return $form;
	}

	/**
	 * Traity balíčku vracejí z getEntityClass() i rozhraní (ConfigurationFormTrait) - instanci
	 * dostane entita projektu, která ho implementuje.
	 */
	protected function createEntity(): ?object
	{
		$class = $this->getEntityClass();
		if ($class === null) {
			return null;
		}
		if (interface_exists($class)) {
			$class = $this->_em->findEntityClassByInterface($class);
		}
		return new $class();
	}
}
