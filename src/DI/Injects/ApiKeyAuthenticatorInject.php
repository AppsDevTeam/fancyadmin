<?php

namespace ADT\FancyAdmin\DI\Injects;

use ADT\FancyAdmin\Model\Security\ApiKeyAuthenticator;
use Kdyby\Autowired\Attributes\Autowire;

trait ApiKeyAuthenticatorInject
{
	#[Autowire]
	protected ApiKeyAuthenticator $_apiKeyAuthenticator;
}
