# RestApi mutation upgrade notes (ON\Data Session cutover)

## Removed relation connect/disconnect events

The legacy mutation engine emitted relation-specific lifecycle events:

- `RelationConnecting` / `restapi.relation.connecting`
- `RelationConnected` / `restapi.relation.connected`
- `RelationDisconnecting` / `restapi.relation.disconnecting`
- `RelationDisconnected` / `restapi.relation.disconnected`

Those events were removed with `MutationQueue` / relation persistence handlers. They do not match the Directus payload model used by the Session pipeline:

- Implicit to-many arrays express **final membership** (link / unlink), not discrete connect/disconnect commands.
- Explicit `{ create, update, delete }` mutates **represented rows**, not a separate relation-edge API.
- Unlinking an omitted implicit member does **not** delete the related row and does **not** emit a dedicated relation event.

There is **no replacement event** for pure relation membership changes (link/unlink only).

This is a **deliberate extension API break**, not full event parity with the legacy engine.
Extensions that relied on connect/disconnect notifications for silent membership changes must
be redesigned (for example, compare before/after relation loads in item after-events, or
accept that pure assignment is silent).

### What remains

Item lifecycle events on represented rows:

| Before | After |
|--------|-------|
| `ItemCreating` | `ItemCreated` |
| `ItemUpdating` | `ItemUpdated` |
| `ItemDeleting` | `ItemDeleted` |

Traversal:

- **before:** parent → children
- **after:** children → parent (only after successful flush)

### How to migrate extensions

| Old behavior | New approach |
|--------------|--------------|
| Listen for `RelationConnected` | **Partial substitute only:** `ItemCreating` / `ItemUpdating` when the payload creates or updates that related row, or reparents an existing `HasOne` / `HasMany` child (updating its foreign key). Bare `BelongsTo`, `M2M`, and retained `HasOne` / `HasMany` references (scalar IDs or ID-only objects without field edits) emit **no** item event on the target |
| Listen for `RelationDisconnected` | **Partial substitute only:** `ItemDeleting` when the payload uses explicit `delete` or omits an `exclusive` child; `ItemUpdating` when unlinking a nullable `HasOne` / `HasMany` child (nulling its foreign key). `M2M` unlink emits **no** event on the target |
| `tags: { connect: [1] }` | `tags: [1, …]` (include all desired members) |
| `tags: { disconnect: [2] }` | Omit `2` from the implicit membership array |
| `preventDefault()` on relation events | Use `preventDefault()` on item before-events (`ItemCreating` / `ItemUpdating` / `ItemDeleting`) |

Do not restore fake connect/disconnect events for compatibility.
