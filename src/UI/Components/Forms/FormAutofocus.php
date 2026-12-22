<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\UI\Components\Forms;

/** Kdy formulář v bočním panelu nebo modalu dostane po otevření kurzor do prvního pole */
enum FormAutofocus
{
	case Always;
	case NewOnly;
	case Never;
}
