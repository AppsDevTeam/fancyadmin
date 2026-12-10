<?php

namespace ADT\FancyAdmin\DI\Injects;

use ADT\FancyAdmin\Model\Security\ApiKeyScopes;
use Kdyby\Autowired\Attributes\Autowire;

trait ApiKeyScopesInject
{
	#[Autowire]
	protected ApiKeyScopes $_apiKeyScopes;
}
