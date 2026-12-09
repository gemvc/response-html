<?php

declare(strict_types=1);

namespace Gemvc\Response\Html;

/**
 * Thrown when a template cannot be resolved, violates directory boundaries,
 * contains invalid syntax, or fails during rendering.
 */
class TemplateException extends \RuntimeException
{
}