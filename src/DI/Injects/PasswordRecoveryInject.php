<?php

namespace ADT\FancyAdmin\DI\Injects;

use ADT\FancyAdmin\Model\Security\PasswordRecovery;
use Kdyby\Autowired\Attributes\Autowire;

trait PasswordRecoveryInject
{
	#[Autowire]
	protected PasswordRecovery $_passwordRecovery;
}
