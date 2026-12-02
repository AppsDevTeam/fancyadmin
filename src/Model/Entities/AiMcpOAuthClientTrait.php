<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Entities;

use ADT\AiChat\Mcp\OAuth\OAuthClientTrait;

/**
 * Sloupce mapuje OAuthClientTrait z adt/ai-chat; entita projektu přidá jen id.
 */
trait AiMcpOAuthClientTrait
{
	use OAuthClientTrait;
}
