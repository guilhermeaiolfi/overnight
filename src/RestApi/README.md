# RestApi Extension — Architecture

Developer reference for the REST API read and mutation pipeline built on `ON\Data`, collection policies, and collection behaviors.

User-facing API docs: [`docs/extensions/rest-api.md`](../../docs/extensions/rest-api.md).  
Collection policies & behaviors: [`docs/collection-policies.md`](../../docs/collection-policies.md).

---

## Pipeline

### Reads (`ListAction`, `GetAction`, `PerformAction`)

```text
Directus query params
    → DirectusQueryParser::authorize() (PolicyGate + PolicyResolver::readableFields)
    → Behavior::handle()
    → QueryScopePlanner::plan() (policy.* + behavior scope.* across root, relations, M2M membership)
    → DirectusQueryParser::parse() on scoped DataRuntime
    → SelectQuery::fetchAll() / fetchOne()
    → strip internal hydration keys + ON\Data\Mapper wire output
```

### Writes (`MutationCoordinator`)

```text
Directus payload
    → PolicyGate::authorize() (root action + writableFields)
    → Behavior::handle()
    → DirectusPayloadParser (ToOneMutation / ToManyImplicitMutation / ToManyExplicitMutation)
    → QueryScopePlanner::plan() across root, nested targets, and M2M membership collections
    → DirectusMutationBinder (scoped lookups + nested PolicyGate checks + Session save/relation intents)
    → Session::flush(
          transformer: FlushHooks + pre-SQL available-field validation,
          beforeCommit: ExecutedWriteValidator over getExecutedWrites()
      )
    → FlushHooks::afterCommit() (including RevisionAddon and best-effort Auditable)
    → Authorized scoped Action::Get reload (or 204 when write-only)
```

Batch operations (`batchCreate`, `batchUpdate`, `batchDelete`) share one `Session` and one transactional `Session::flush()`.

---

## Normalized relation mutations

| Type | Wire shape | Semantics |
|------|------------|-----------|
| `ToOneMutation` | `null` \| identity \| object | clear, assign existing, create/update nested target |
| `ToManyImplicitMutation` | array of identities/objects | **final membership**; omitted current members are **unlinked** (or deleted if `exclusive(true)`) |
| `ToManyExplicitMutation` | `{ create, update, delete }` | incremental deltas only; `delete` removes the **represented** row |

### Existing related-item validation

Any payload referencing an existing related identity is verified through the scoped `DataRuntime` before flush:

| Path | Existence & Scope | Relation scope |
|------|-------------------|----------------|
| To-one scalar / object identity | Required (in caller scope) | N/A (assignment) |
| Implicit identity (with or without updates) | Required (in caller scope) | **Not** required — may assign an unrelated existing item |
| Explicit `update` / `delete` | Required (in caller scope) | **Required** — must be in `RelationBaseline` for that owner+relation |
| Nested identities | Same rules recursively | Same rules recursively |

Errors:

| Code | Meaning |
|------|---------|
| `UNAUTHENTICATED` / `FORBIDDEN` | Collection policy or behavior guard denied access (401 / 403) |
| `VALIDATION_ERROR` | Pre-SQL available-field or `beforeCommit` `ExecutedWriteValidator` failure (400) |
| `RELATED_NOT_FOUND` | Represented identity does not exist in caller scope (404) |
| `INVALID_RELATION_TARGET` | Exists but is not a current member of this relation (400) |
| `DUPLICATE_RELATED_IDENTITY` | Same normalized identity appears twice in one relation payload (400) |

---

## Package map

```text
src/RestApi/
├── Action/Directus/             List, Get, Create, Update, Delete, Batch*, Files, PerformAction
├── Addon/                       RevisionAddon (Behavior), SchemaAddon
├── Mutation/
│   ├── MutationCoordinator.php  create/update/delete/batch*/perform on FlushHooks + ExecutedWriteValidator
│   ├── DirectusMutationBinder.php
│   ├── MutationSchemaFactory.php
│   ├── RelationBaselineReader.php / RelationBaseline.php
│   ├── SessionFactory.php
│   ├── BoundMutation.php
│   ├── FileUploadEventEmitter.php
│   └── Payload/                 DirectusPayloadParser, ToOne*, ToMany*
└── Query/
    ├── AuthorizedQueryPlan.php
    ├── QueryContext.php
    ├── RestConditionTag.php
    └── Parser/DirectusQueryParser.php
```
