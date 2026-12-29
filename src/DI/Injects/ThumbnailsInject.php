<?php

namespace ADT\FancyAdmin\DI\Injects;

use ADT\FancyAdmin\Model\Images\Thumbnails;
use Kdyby\Autowired\Attributes\Autowire;

trait ThumbnailsInject
{
	#[Autowire]
	protected Thumbnails $_thumbnails;
}
