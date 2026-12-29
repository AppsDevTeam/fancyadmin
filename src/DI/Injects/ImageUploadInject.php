<?php

namespace ADT\FancyAdmin\DI\Injects;

use ADT\FancyAdmin\Model\Images\ImageUpload;
use Kdyby\Autowired\Attributes\Autowire;

trait ImageUploadInject
{
	#[Autowire]
	protected ImageUpload $_imageUpload;
}
