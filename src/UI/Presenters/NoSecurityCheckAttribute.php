<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\UI\Presenters;

use Attribute;

/** Panel zprava nemá jiné právo než stránka (nebo si ho ověří sám), viz AuthPresenterTrait::createComponent() */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class NoSecurityCheckAttribute
{
}
