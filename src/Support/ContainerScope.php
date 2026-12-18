<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Support;

/**
 * Identifies the current scope of the container, such as a request or a queued job.
 *
 * It is bound as scoped, so the container returns another instance once a new scope starts.
 */
class ContainerScope {}
