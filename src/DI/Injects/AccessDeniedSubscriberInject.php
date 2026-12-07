<?php

namespace ADT\FancyAdmin\DI\Injects;

use ADT\FancyAdmin\Model\Audit\AccessDeniedSubscriber;
use Kdyby\Autowired\Attributes\Autowire;

trait AccessDeniedSubscriberInject
{
	#[Autowire]
	protected AccessDeniedSubscriber $_accessDeniedSubscriber;
}
