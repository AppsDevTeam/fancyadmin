<?php

namespace ADT\FancyAdmin\UI\Components\Grids\Traits\Editable;

use ADT\Datagrid\Component\EditParams;
use ADT\FancyAdmin\UI\Presenters\SecurityCheckAttribute;
use Nette\Security\Resource;
use ReflectionMethod;

trait Editable
{
	protected function allowEdit(): ?EditParams
	{
		return new EditParams('edit!', $this->getEditAclResource('edit!'));
	}

	/**
	 * Grid vola cilovou metodu presenteru (handleEdit) primo z PHP, takze Nette u ni nespusti checkRequirements()
	 * a jeji SecurityCheckAttribute by se neoveril - uzivatel, ktery smi na stranku, by editoval i tam, kde
	 * handleEdit vyzaduje prisnejsi resource. Grid ACL z EditParams overi pred volanim i pri vykresleni tlacitka,
	 * proto se sem predava resource z atributu: prvni, ktery uzivatel nema (vic atributu = musi mit vsechny).
	 */
	protected function getEditAclResource(string $redirect): ?Resource
	{
		if (!str_ends_with($redirect, '!')) {
			return null;
		}

		$presenter = $this->getPresenter();
		$methodName = 'handle' . ucfirst(rtrim($redirect, '!'));
		if (!method_exists($presenter, $methodName)) {
			return null;
		}

		$resources = array_map(
			fn($attribute): Resource => $attribute->newInstance()->getResourceName(),
			(new ReflectionMethod($presenter, $methodName))->getAttributes(SecurityCheckAttribute::class)
		);
		foreach ($resources as $resource) {
			if (!$presenter->getUser()->isAllowed($resource)) {
				return $resource;
			}
		}

		return $resources[0] ?? null;
	}
}
