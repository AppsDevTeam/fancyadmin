<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Security;

use Attribute;

/**
 * Oprávnění, která musí mít API klíč, aby směl volat presenter nebo jeho metodu (action, render, handle).
 * Vynucuje ho UI\Presenters\Api\ApiKeyAuthentication. Klíč musí mít všechna uvedená oprávnění, a to i
 * přes víc atributů (na třídě i na metodě).
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class RequiresApiScope
{
	/** @var list<ApiKeyScope> */
	public readonly array $scopes;

	public function __construct(ApiKeyScope ...$scopes)
	{
		$this->scopes = array_values($scopes);
	}
}
