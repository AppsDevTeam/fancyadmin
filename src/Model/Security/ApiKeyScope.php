<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Security;

use BackedEnum;

/**
 * Oprávnění API klíče, které nadefinuje projekt jako enum s řetězcovými hodnotami
 * a zaregistruje v `fancyadmin: apiKeys: scopeEnum:`. Hodnota se ukládá do ApiKeyTrait::$scopes,
 * takže ji po nasazení neměňte - klíče by o oprávnění přišly.
 */
interface ApiKeyScope extends BackedEnum
{
	/** Popisek do formuláře a gridu, typicky překladový klíč. */
	public function getLabel(): string;
}
