<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Tests\Fixtures;

use ADT\FancyAdmin\Model\Security\ApiKeyScope;

enum TestApiKeyScope: string implements ApiKeyScope
{
	case OrdersRead = 'orders.read';
	case CatalogWrite = 'catalog.write';

	public function getLabel(): string
	{
		return 'app.apiKeys.scopes.' . $this->name;
	}
}

enum TestIntApiKeyScope: int implements ApiKeyScope
{
	case Read = 1;

	public function getLabel(): string
	{
		return 'read';
	}
}

enum TestUnrelatedEnum: string
{
	case Read = 'read';
}
