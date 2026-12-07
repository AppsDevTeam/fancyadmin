<?php

namespace ADT\FancyAdmin\DI\Injects;

use ADT\FancyAdmin\Model\Audit\AdminActionAudit;
use Kdyby\Autowired\Attributes\Autowire;

trait AdminActionAuditInject
{
	#[Autowire]
	protected AdminActionAudit $_adminActionAudit;
}
