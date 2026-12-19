<?php

declare(strict_types=1);

namespace Plumber\RabbitMq\Exception;

use RuntimeException;

/**
 * The broker nacked a published message (a queue at its length limit with reject-publish, for example).
 */
final class PublishRefused extends RuntimeException {}
