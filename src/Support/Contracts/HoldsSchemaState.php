<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Support\Contracts;

/**
 * Marks resolver classes that hold state which is registered while building the schema.
 *
 * Their instance is kept as long as the schema, since a new one would lack that state.
 * They must not depend on scoped services.
 */
interface HoldsSchemaState {}
