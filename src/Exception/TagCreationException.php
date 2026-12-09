<?php declare(strict_types=1);

namespace ImboReleaser\Exception;

/**
 * Tag reference creation failed, but the reference may already exist on GitHub.
 */
class TagCreationException extends RuntimeException
{
}
