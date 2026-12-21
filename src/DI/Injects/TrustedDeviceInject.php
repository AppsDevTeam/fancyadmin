<?php

namespace ADT\FancyAdmin\DI\Injects;

use ADT\FancyAdmin\Model\Security\TrustedDevice;
use Kdyby\Autowired\Attributes\Autowire;

trait TrustedDeviceInject
{
	#[Autowire]
	protected TrustedDevice $_trustedDevice;
}
