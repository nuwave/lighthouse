# Lighthouse

Lighthouse is a schema-first GraphQL framework for Laravel.

## Nested mutations

**Nested connect**:
A `connect` operation in a nested mutation input that relates a model to existing models by their keys.
_Avoid_: Link, attach

**Connect target**:
The related model class and key column a nested connect refers to.
_Avoid_: Related, owner

**Pending connect**:
A nested connect checked against the foreign key its model holds when the transactional mutation that covers it finishes.
_Avoid_: Deferred connect, queued connect
