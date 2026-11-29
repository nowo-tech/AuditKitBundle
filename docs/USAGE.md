# Usage

## Table of contents

- [Configuration profiles](#configuration-profiles)
- [Quick start with AuditableTrait](#quick-start-with-auditabletrait)
- [Traits and interfaces](#traits-and-interfaces)
- [Custom property names](#custom-property-names)
- [Opt-in without the traits (since 1.13)](#opt-in-without-the-traits-since-113)
- [Opt-out per entity](#opt-out-per-entity)
- [Blame fields without the trait](#blame-fields-without-the-trait)
- [Public UUID](#public-uuid)
- [Append-only created-at](#append-only-created-at)
- [Escaping LIKE searches](#escaping-like-searches)
- [Full-text search](#full-text-search)
- [Batched deletes](#batched-deletes)
- [Action log](#action-log)
  - [Entity](#entity)
  - [Existing table (no migration)](#existing-table-no-migration)
  - [Recording](#recording)
  - [Querying](#querying)
    - [Read port (since 2.1)](#read-port-since-21)
  - [Purging](#purging)
  - [Timeline partial](#timeline-partial)
  - [Timeline avatars (1.11)](#timeline-avatars-111)
- [Traceability (since 2.2)](#traceability-since-22)
  - [Columns](#columns)
  - [Correlation id](#correlation-id)
  - [Changes (before → after)](#changes-before--after)
  - [Reading by correlation id](#reading-by-correlation-id)
  - [Timeline contract](#timeline-contract)
  - [Worker mode](#worker-mode)
- [Hash chain (since 2.3)](#hash-chain-since-23)
- [Overriding templates](#overriding-templates)
- [Doctrine migrations](#doctrine-migrations)
- [Behaviour summary](#behaviour-summary)
- [Using it from a DDD / hexagonal application](#using-it-from-a-ddd--hexagonal-application)
  - [Standard host](#standard-host)
  - [DDD host](#ddd-host)
  - [Action log flush mode (since 1.15)](#action-log-flush-mode-since-115)
- [Related bundles](#related-bundles)

## Configuration profiles

Since **1.1.0**, settings can be grouped under named **profiles** when the application has more than one user entity. Each profile maps a `user_class` to its own field names, `timestamp_type`, and `blameable` / `timestampable` flags.

The listener resolves the profile automatically from the authenticated entity class at runtime. Timestamps fall back to `default_profile` when no user is present (CLI/guest) or when the user class is not mapped to any profile.

See [Configuration — Profiles](CONFIGURATION.md#profiles) for the YAML structure.

## Quick start with AuditableTrait

```php
use Doctrine\ORM\Mapping as ORM;
use Nowo\AuditKitBundle\Model\AuditableTrait;

#[ORM\Entity]
class Article
{
    use AuditableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;
}
```

Generate and run a Doctrine migration for the new columns. On persist/update, the listener sets:

- `createdAt` / `updatedAt` — always (when `timestampable: true`)
- `createdBy` / `updatedBy` — when an authenticated user matches `user_class` (nullable in CLI or guest context)

## Traits and interfaces

| Trait | Fields | Interface |
| ----- | ------ | --------- |
| `TimestampableTrait` | `createdAt`, `updatedAt` | `TimestampableInterface` |
| `BlameableTrait` | `createdBy`, `updatedBy` | `BlameableInterface` |
| `AuditableTrait` | all four | `AuditableInterface` |

`BlameableTrait` maps `createdBy` / `updatedBy` as `ManyToOne` to `Nowo\AuditKitBundle\Model\AuditUserInterface`. The bundle resolves that interface to the **default profile** `user_class` through `doctrine.orm.resolve_target_entities` (implementing the interface on your user entity is optional). If another profile's user class must be the target, declare the blame properties yourself (see [Blame fields without the trait](#blame-fields-without-the-trait)), or override the mapping with your own `resolve_target_entities` entry.

No `#[ORM\EntityListeners]` attribute is needed: the bundle registers a global Doctrine `prePersist` / `preUpdate` listener and only touches auditable entities.

## Custom property names

Map config keys to your entity properties:

```yaml
nowo_audit_kit:
    user_class: App\Entity\User
    fields:
        created_by: createdByUser
        updated_by: updatedByUser
```

## Opt-in without the traits (since 1.13)

A class is audited without any AuditKit interface or trait when it is listed in `auditable_entities` (the class, a
parent class or an interface of your own), or when it carries `#[Auditable]` (`attribute_opt_in`, `true` by default
since 2.0; set it to `false` to keep the 1.x rule that ignores the attribute alone). Each configured field is
written only when it exists, is writable (setter or public property) and accepts the value; any other is skipped and
a warning is logged once per class and field. `#[Auditable(enabled: false)]`, also on a parent class, always opts out.
The mapping is yours.

```yaml
nowo_audit_kit:
    user_class: App\Entity\User
    auditable_entities:
        - App\Infrastructure\Persistence\AuditedRecord   # your marker interface
```

```php
#[ORM\Entity]
class Invoice implements AuditedRecord   // no AuditKit import
{
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $createdAt = null;
    // ... getCreatedAt() / setCreatedAt(), same for updatedAt
}
```

## Opt-out per entity

```php
use Nowo\AuditKitBundle\Attribute\Auditable;

#[Auditable(enabled: false)]
#[ORM\Entity]
class LegacyRecord
{
    use AuditableTrait;
}
```

## Blame fields without the trait

When you need a custom `ManyToOne` mapping (e.g. typed to your `User` entity), implement the interface and declare columns manually — see `demo/symfony8/src/Entity/Article.php`.

## Public UUID

Since **1.4.0**. Expose an opaque identifier in URLs while integer primary keys stay internal:

```php
use Doctrine\ORM\Mapping as ORM;
use Nowo\AuditKitBundle\Model\PublicUuidInterface;
use Nowo\AuditKitBundle\Model\PublicUuidTrait;

#[ORM\Entity]
class Project implements PublicUuidInterface
{
    use PublicUuidTrait; // uuid: string(36), not null
}
```

- `PublicUuidListener` (registered by the bundle, `prePersist`) calls `ensureUuid()` on every entity implementing `PublicUuidInterface`; other entities are ignored. It runs whatever the audit profile configuration is.
- `ensureUuid()` assigns a UUID v7 (RFC 4122) only when the value is empty; call it from the constructor if the UUID is needed before flush.
- `assignUuid($uuid)` forces a stable value (fixtures, preloaded configuration): the value is trimmed, an empty value is ignored and a non-RFC value throws `InvalidArgumentException` with message `invalid_uuid:<value>`.

## Append-only created-at

Since **1.4.0**. For rows that are written once (logs, events, history), `CreatedAtImmutableTrait` maps a **non-null** `createdAt` (`datetime_immutable`) set by the entity itself:

```php
use Nowo\AuditKitBundle\Model\CreatedAtImmutableTrait;

#[ORM\Entity]
class LoginEvent
{
    use CreatedAtImmutableTrait;

    public function __construct()
    {
        $this->initializeCreatedAt();
    }
}
```

| | `TimestampableTrait` | `CreatedAtImmutableTrait` |
| --- | --- | --- |
| Columns | `createdAt`, `updatedAt` (nullable) | `createdAt` (not null) |
| Written by | the audit listener (`prePersist` / `preUpdate`) | the entity constructor (`initializeCreatedAt()`) |
| Use for | editable entities | append-only rows |

Use one or the other on a given entity, not both (same `createdAt` property).

## Escaping LIKE searches

Since **1.4.0**. `Nowo\AuditKitBundle\Doctrine\SqlLike` escapes `\`, `%` and `_` in user input. Always append `SqlLike::ESCAPE_CLAUSE` (`ESCAPE '\'`): MySQL uses `\` as default escape character but SQLite has none, so the explicit clause gives the same result on both.

```php
use Nowo\AuditKitBundle\Doctrine\SqlLike;

$qb->andWhere('p.name LIKE :q ' . SqlLike::ESCAPE_CLAUSE)
    ->setParameter('q', SqlLike::contains($term)); // '%' . SqlLike::escape($term) . '%'
```

## Full-text search

Since **1.7.0**. `Nowo\AuditKitBundle\Doctrine\SqlFulltext` builds a DQL text condition: on MySQL / MariaDB it uses the `FULLTEXT` index (`MATCH … AGAINST` in boolean mode, every word required as a prefix); on other platforms (SQLite, PostgreSQL, …), and when the query has no usable word, it falls back to an escaped `LIKE` with [`SqlLike`](#escaping-like-searches). Specification: [`specs/005-sql-fulltext`](../specs/005-sql-fulltext/spec.md).

**Requirement (MySQL / MariaDB):** register a `MATCH` DQL function that accepts `AGAINST(:q BOOLEAN)`, for example `MatchAgainst` from [`beberlei/doctrineextensions`](https://github.com/beberlei/DoctrineExtensions). The bundle does not require it.

```yaml
# config/packages/doctrine.yaml
doctrine:
    orm:
        dql:
            string_functions:
                MATCH: DoctrineExtensions\Query\Mysql\MatchAgainst
```

The fields must be the columns of one `FULLTEXT` index, in index order (e.g. `#[ORM\Index(columns: ['title', 'culprit'], flags: ['fulltext'])]`).

```php
use Nowo\AuditKitBundle\Doctrine\SqlFulltext;

// 4th argument: bool, or a Doctrine DBAL Connection / platform (MySQL and MariaDB use FULLTEXT)
[$condition, $parameters] = SqlFulltext::clause(['i.title', 'i.culprit'], $term, 'q', $this->getEntityManager()->getConnection());
$qb->andWhere($condition);
foreach ($parameters as $name => $value) {
    $qb->setParameter($name, $value);
}
// MySQL:  MATCH(i.title, i.culprit) AGAINST(:q BOOLEAN) > 0               q = '+fatal* +e2e* +xss*'  ("Fatal e2e-xss")
// Others: (i.title LIKE :q ESCAPE '\' OR i.culprit LIKE :q ESCAPE '\')    q = '%Fatal e2e-xss%'
```

- `SqlFulltext::booleanQuery($term)` — lower-cases and splits like the InnoDB parser (on anything but letters, digits and `_`), drops words shorter than the minimum token length (default `3`, InnoDB `innodb_ft_min_token_size`) and stopwords (default `SqlFulltext::INNODB_STOPWORDS`), removes duplicates and returns `+word*` terms, or `""` (then `clause()` uses `LIKE`). Pass `$minTokenLength` / `$stopwords` to `clause()` or `booleanQuery()` when the server uses other settings (e.g. `innodb_ft_min_token_size`, a custom `innodb_ft_server_stopword_table`, or MyISAM's `ft_min_word_len = 4`).
- `SqlFulltext::snippet($text, $term, $width = 90)` — about `$width` characters around the first literal, case-insensitive match of a query word, with `…` at the cuts (the start of the text when no word matches literally, e.g. a FULLTEXT prefix match). Escape it in the template as usual.
- `SqlFulltext::isMysql($connectionOrPlatform)` — the platform check used by `clause()` (`AbstractMySQLPlatform`).
- Ranking is not applied: order the results yourself (e.g. by date). Boolean mode does not sort by relevance.

## Batched deletes

Since **1.6.0**. `Nowo\AuditKitBundle\Doctrine\KeysetDelete::run()` deletes the rows that match a `WHERE` clause in short primary-key batches, on DBAL (outside the unit of work). Each batch is `SELECT id … WHERE (<where>) AND id > <last id> ORDER BY id` with the platform limit, then `DELETE … WHERE id IN (…)`, each in autocommit, until a short batch. Use it for purges and mass clears where one `DELETE … WHERE …` would hold locks and undo for millions of rows. Specification: [`specs/004-keyset-delete`](../specs/004-keyset-delete/spec.md).

```php
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Nowo\AuditKitBundle\Doctrine\KeysetDelete;

// Positional placeholders
$deleted = KeysetDelete::run(
    $connection,
    'messenger_processed_messages',
    'finished_at <= ? AND failure_type IS NULL',
    [$cutoff],
    [Types::DATETIME_IMMUTABLE],
    batchSize: 2000,
);

// Named placeholders and array parameters; joins go in the clause as IN (SELECT …)
$deleted = KeysetDelete::run(
    $connection,
    'issue_history',
    'issue_id IN (SELECT id FROM issue WHERE project_id = :project) AND kind IN (:kinds)',
    ['project' => $projectId, 'kinds' => ['a', 'b']],
    ['project' => ParameterType::INTEGER, 'kinds' => ArrayParameterType::STRING],
);
```

- `$where` may be empty (every row). `$table`, `$where` and `$idColumn` (default `id`) are inserted as is: quote reserved identifiers yourself and keep user input in `$params`.
- The name `:keysetDeleteAfterId` (`KeysetDelete::AFTER_ID_PARAMETER`) is reserved for named parameters.
- Integer ids are bound as integers; string primary keys (UUID, …) work too, following the database order.
- Returns the number of deleted rows. `ActionLogRepository::purgeBefore()` uses it.
- Since 1.17, outside a transaction of the connection, a batch that meets a deadlock or a serialization failure is run again (at most twice). A lock conflict that remains, or a lock wait timeout, is thrown as `Nowo\TransactionDoctrine\WriteUnit\ConcurrencyConflict` with `committed` true when earlier batches were deleted (`CONFLICT_002`). Inside your transaction the DBAL exception is rethrown unchanged. See [CONCURRENCY.md](CONCURRENCY.md).

## Action log

Since **1.5.0**. An opt-in, append-only log of *who did what, to whom*: admin actions, membership changes, page views. It is independent of the entity-level audit fields above. Specification: [`specs/003-action-log`](../specs/003-action-log/spec.md).

The examples below use `AbstractActionLog` (actor / subject relations to your user entity). Since 1.14 a host that
references users by id extends `AbstractIdActionLog` instead and records with `recordIds()`; see
[Using it from a DDD / hexagonal application](#using-it-from-a-ddd--hexagonal-application).

### Entity

Extend the mapped superclass and declare the table, indexes and repository in the host:

```php
use Doctrine\ORM\Mapping as ORM;
use Nowo\AuditKitBundle\ActionLog\AbstractActionLog;

#[ORM\Entity(repositoryClass: UserActionRepository::class)]
#[ORM\Table(name: 'user_action')]
#[ORM\Index(name: 'idx_user_action_subject_created', columns: ['subject_id', 'created_at'])]
#[ORM\Index(name: 'idx_user_action_actor_created', columns: ['actor_id', 'created_at'])]
#[ORM\Index(name: 'idx_user_action_created', columns: ['created_at'])]
#[ORM\Index(name: 'idx_user_action_scope_created', columns: ['scope', 'created_at'])]
class UserAction extends AbstractActionLog
{
}
```

| Field | Column | Mapping |
| --- | --- | --- |
| `id` | `id` | int, generated |
| `action` | `action` | string 48, not null (enum backing value or string key) |
| `actor` | `actor_id` | `ManyToOne` to the default profile `user_class`, nullable, `ON DELETE SET NULL` |
| `subject` | `subject_id` | same as `actor` |
| `context` | `context` | json, not null (`[]` by default) |
| `scope` | `scope` | string 64, nullable (project / tenant / group key, indexed by the host) |
| `ipAddress` | `ip_address` | string 45, nullable |
| `createdAt` | `created_at` | `datetime_immutable`, not null, set in the constructor (`CreatedAtImmutableTrait`) |

Column names are explicit, so they do not depend on the Doctrine naming strategy. The bundle registers the Doctrine mapping of `AbstractActionLog` on the default entity manager (see [`action_log.register_mapping`](CONFIGURATION.md#action-log)). `actor` and `subject` target `AuditUserInterface`, which the bundle already resolves to the default profile `user_class`.

Then enable it:

```yaml
nowo_audit_kit:
    action_log:
        entity_class: App\Entity\UserAction
```

### Existing table (no migration)

Rename columns with Doctrine overrides when the table already exists. Example for Beacon's `user_action` table (`subject_user_id`, `project_uuid` VARCHAR(36), four named indexes):

```php
#[ORM\Entity(repositoryClass: UserActionRepository::class)]
#[ORM\Table(name: 'user_action')]
#[ORM\Index(name: 'idx_user_action_subject_created', columns: ['subject_user_id', 'created_at'])]
#[ORM\Index(name: 'idx_user_action_actor_created', columns: ['actor_id', 'created_at'])]
#[ORM\Index(name: 'idx_user_action_created', columns: ['created_at'])]
#[ORM\Index(name: 'idx_user_action_project_created', columns: ['project_uuid', 'created_at'])]
#[ORM\AttributeOverrides([
    new ORM\AttributeOverride(name: 'scope', column: new ORM\Column(name: 'project_uuid', length: 36, nullable: true)),
])]
#[ORM\AssociationOverrides([
    new ORM\AssociationOverride(name: 'subject', joinColumns: [
        new ORM\JoinColumn(name: 'subject_user_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL'),
    ]),
])]
class UserAction extends AbstractActionLog
{
    public function getActionType(): UserActionType
    {
        return UserActionType::from($this->getAction());
    }
}
```

An override replaces the whole column / join column definition: repeat `length`, `nullable` and `onDelete`. Check with `php bin/console doctrine:schema:update --dump-sql` (expected: nothing). The bundle test suite runs this exact comparison against a copy of the Beacon entity on SQLite and MySQL 8.

### Recording

```php
use Nowo\AuditKitBundle\ActionLog\ActionLogRecorder;

public function __construct(private ActionLogRecorder $actions) {}

// Persisted, flushed with your own writes:
$this->actions->record(UserActionType::GroupCreated, $actor, $subject, ['group_uuid' => $group->getUuid()]);

// Navigation / view events with no other write:
$this->actions->recordAndFlush('project.opened', $actor, context: ['project_uuid' => $uuid], scope: $uuid);
```

- `action`: a `BackedEnum` (its backing value is stored) or a string.
- The client IP comes from the current request (`RequestStack`); `null` in CLI or with `capture_ip: false`.
- With `scope_context_key: project_uuid`, `context.project_uuid` is copied into `scope` when no `$scope` is passed (non-empty string that fits the column; otherwise `null`).
- The row is a plain entity: `getAction()`, `isAction()`, `getActor()`, `getSubject()`, `getContext()`, `getScope()`, `getIpAddress()`, `getCreatedAt()`. Hosts may narrow getters covariantly (`getActor(): ?User`).

### Querying

Extend the base repository:

```php
use Doctrine\Persistence\ManagerRegistry;
use Nowo\AuditKitBundle\ActionLog\ActionLogRepository;

/** @extends ActionLogRepository<UserAction> */
class UserActionRepository extends ActionLogRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, UserAction::class);
    }
}
```

```php
use Nowo\AuditKitBundle\ActionLog\ActionLogCriteria;

$rows = $repository->findByCriteria(new ActionLogCriteria(
    involving: $user,              // actor OR subject (also: actor:, subject:)
    scope: [$uuidA, $uuidB],       // one string or a list
    actions: $allowedActions,      // one action or a list of enums / strings
    from: new DateTimeImmutable('-30 days'),
    to: null,
    limit: 50,
    offset: 0,
));
$total  = $repository->countByCriteria($criteria);
$latest = $repository->findLatest(50);
$mine   = $repository->findInvolving($user, $allowedActions);
```

Results are ordered `createdAt DESC, id DESC` with actor and subject fetch-joined. `null` means "no filter"; an empty list (`actions: []`, `scope: []`) matches nothing, so a computed allow-list never widens the query. Since 2.1 the `scope` filter (your tenant boundary) matches byte for byte whatever the column collation: on MySQL / MariaDB `*_ci` / PAD SPACE columns, `Tenant-A` or `tenant-a ` rows are never returned or counted for `tenant-a` (each row is re-checked with `===`). `createCriteriaQueryBuilder()` is protected for host-specific queries.

#### Read port (since 2.1)

Type-hint `ActionLogReaderInterface` instead of the repository (no subclass needed; the bundle registers it when
`action_log.entity_class` is set). It returns `ActionLogView` snapshots, never entities, and pages with a keyset
cursor:

```php
use Nowo\AuditKitBundle\ActionLog\ActionLogCriteria;
use Nowo\AuditKitBundle\ActionLog\ActionLogCursor;
use Nowo\AuditKitBundle\ActionLog\ActionLogReaderInterface;

public function __construct(private ActionLogReaderInterface $actionLog) {}

$after = ActionLogCursor::fromToken($request->query->getString('cursor')); // null: first page (or bad token)
$page  = $this->actionLog->pageByCriteria(new ActionLogCriteria(involving: $userId, scope: $tenant, limit: 50), $after);
foreach ($page->items as $view) {
    // $view->id, ->action, ->actorId, ->subjectId, ->context, ->scope, ->ipAddress, ->createdAt
}
$next = $page->next?->toToken();   // null on the last page

$total  = $this->actionLog->countByCriteria(new ActionLogCriteria(involving: $userId));
$latest = $this->actionLog->latestEntries(20);
$mine   = $this->actionLog->pageInvolving($userId, $allowedActions, limit: 50, after: $after);
```

- Newest first (`createdAt DESC, id DESC`); the next page holds the rows strictly older than the cursor, so rows
  recorded meanwhile never repeat or shift what was already listed. `ActionLogCriteria::$offset` is ignored here.
- `limit` is clamped to 1…`ActionLogReaderInterface::MAX_LIMIT` (1000).
- The token is not signed: it only says where to resume. Every page still applies your criteria (tenant scope,
  allowed actions), so a crafted token cannot widen what a caller sees. The scope filter compares byte for byte
  (`===` re-check of every row), whatever the collation of the `scope` column.
- Id mode (`AbstractIdActionLog`): filters match byte for byte (look-alike ids never match), rows are read as arrays
  and never enter the entity manager. Relation mode: user ids come from the related users; rows are hydrated as
  entities, as with `findByCriteria()`.


### Purging

```bash
php bin/console nowo:audit-kit:action-log:purge                        # configured purge.actions, purge.older_than_days
php bin/console nowo:audit-kit:action-log:purge --older-than-days=30 --action=project.opened --action=issue.opened
php bin/console nowo:audit-kit:action-log:purge --all-actions --older-than-days=365
```

Rows are deleted by id in keyset batches with [`KeysetDelete`](#batched-deletes) (`--batch-size`, default `purge.batch_size`): each batch starts after the last id seen, so retained rows are scanned once. Without `--action` and with an empty `purge.actions`, the command refuses unless `--all-actions` is given. From code: `$repository->purgeBefore($before, $actions, $batchSize)` (`null` = every action, `[]` = nothing).

### Timeline partial

With Twig installed, render a list of rows:

```twig
{% include '@NowoAuditKitBundle/action_log/_timeline.html.twig' with {
    entries: entries,
    action_prefix: 'users.activity.action.',   {# action label keys, domain action_domain (messages) #}
    context_prefix: 'users.activity.context.',
} only %}
```

Classes: `nowo-ui-list`, `nowo-ui-list-item`, `nowo-ui-muted`, `nowo-ui-empty` (styled when [`nowo-tech/ui-kit-bundle`](https://github.com/nowo-tech/UiKitBundle) is installed) and `nowo-audit-timeline__*` hooks. Overridable variables: `translation_domain` (default `NowoAuditKitBundle`), `empty_key`, `by_key`, `by_system_key`, `subject_key`, `action_prefix`, `action_domain`, `context_prefix`, `show_ip`, `show_context`, `date_format`, `timeline_id`, `entry_testid`. User labels use `displayName`, then `userIdentifier`, then `id`. Prefer these variables over copying the file; for a full override see [Overriding templates](#overriding-templates).

### Timeline avatars (1.11)

The actor and the subject get a 24 px picture before their name when the application aliases
`Nowo\AuditKitBundle\Avatar\ActionLogAvatarResolverInterface` (default: `NullActionLogAvatarResolver`, no pictures).

```yaml
# config/services.yaml
services:
    Nowo\AuditKitBundle\Avatar\ActionLogAvatarResolverInterface: '@App\Audit\AuditAvatarUrls'
```

- **One call per timeline** (per user class since 1.14.1). The partial calls `nowo_audit_kit_prime_avatars(entries)`
  first: every actor and subject not seen yet goes to **one** `urlsFor(list<object> $users, 24)` call per user class, keyed by `AuditAvatarKey::of($user)` (the id
  as a string). The bundle never calls `urlFor()`. Results are memoised for the unit of work only: the bundle empties the memo at the
  start and end of every main request, of every Messenger message and at `console.terminate` (also on `kernel.reset`),
  and keeps at most 1,000 users at once (since 1.14.1). The memo key is the user class + `AuditAvatarKey::of()`, so
  two user classes with the same id never share a picture; the bundle cannot see tenants, so one unit of work that
  renders timelines for several tenants whose users share ids must inject `ActionLogAvatars` and call `reset()`
  between tenants. Do not run a query per user in the resolver.
- **Who gets none:** a deleted actor ("by system"), a user without an id, and any user the resolver returns null for.
  Return null for anonymised or erased accounts.
- **URL policy** (`Avatar\AvatarUrlPolicy`, the same rules and case table as UiKit's): `https://` without userinfo
  or a same-origin `/path`; `http:`, `data:`, `javascript:`, `blob:`, `//host`, IPv6-literal hosts, ports above 65535,
  backslashes, quotes, `<`, `>`, backtick, control characters (also a trailing line feed) and more than 2048 bytes are
  dropped. The URL should be stable and access-checked when fetched (no bearer secret in it). A resolver that throws
  gives no pictures (and a `warning` log), never an error page.
- **Never return a user-entered URL.** Generate it from the account (e.g. an uploaded file's id): an accepted
  same-origin path is a credentialed `GET` from every viewer of the timeline, and an accepted `https:` host is fetched
  by every viewer's browser.
- **Markup** (`action_log/_avatar.html.twig`, UiKit's avatar classes, decorative because the name follows):

  ```html
  <span class="nowo-ui-avatar nowo-ui-avatar--sm has-image nowo-audit-timeline__avatar" aria-hidden="true" data-nowo-ui-avatar>AL<img
        class="nowo-ui-avatar__image" data-nowo-avatar-image src="/files/…/s64" alt="" width="24" height="24"
        loading="lazy" decoding="async" referrerpolicy="same-origin"></span>
  ```

  With UiKit ≥ 2.26 (`nowo-ui.css` + `js/nowo-ui-avatar.js`) the picture covers the initials once loaded and a broken
  one falls back to the initials. Without UiKit the initials sit next to the picture and a broken picture paints
  nothing.
- `nowo_audit_kit_avatar_url(user)` returns the memoised URL (or null) for hosts that render their own avatar.

## Traceability (since 2.2)

Three opt-in additions tie the action log rows of one unit of work together and say what changed. Nothing changes for a
host that does not opt in: no new column is mapped and no listener is registered.

### Columns

Implement `TraceableActionLogInterface` on your log entity with `TraceableActionLogTrait`:

```php
use Nowo\AuditKitBundle\ActionLog\AbstractActionLog;
use Nowo\AuditKitBundle\ActionLog\TraceableActionLogInterface;
use Nowo\AuditKitBundle\ActionLog\TraceableActionLogTrait;

#[ORM\Entity(repositoryClass: UserActionRepository::class)]
#[ORM\Table(name: 'user_action')]
class UserAction extends AbstractActionLog implements TraceableActionLogInterface
{
    use TraceableActionLogTrait;
}
```

The bundle then maps three nullable columns and one index on that entity (attribute and XML mappings alike), unless you
map a field yourself (for example to rename its column):

| Field | Column | Type |
| --- | --- | --- |
| `correlationId` | `correlation_id` | string 64, nullable, indexed (`idx_audit_corr_<hash>`, unless you declare an index that starts with the column) |
| `causedBy` | `caused_by` | string 64, nullable |
| `changes` | `changes` | json, nullable |

Run `doctrine:migrations:diff` (the DDL is also in [UPGRADING](UPGRADING.md#to-220)).

### Correlation id

The bundle consumes the [nowo-tech/correlation-contract](https://github.com/nowo-tech/correlation-contract) port
`CorrelationIdProviderInterface`. By default it is bound to the contract's `NullCorrelationIdProvider` (no id is
recorded), unless your application or another package binds it.

- **Your application has a provider:** alias it, and every row gets its id. If it also implements
  `Nowo\AuditKitBundle\Correlation\CorrelationContextProviderInterface` (`currentContext(): ?CorrelationContext`), rows
  get `caused_by` too.

  ```yaml
  # config/services.yaml
  Nowo\CorrelationContract\CorrelationIdProviderInterface: '@App\Observability\CorrelationIdProvider'
  ```

- **It has none:** turn on the bundle's provider (`CorrelationIdHolder`):

  ```yaml
  nowo_audit_kit:
      correlation:
          provider: true
          response_header_paths: [/api]   # optional: these responses carry X-Correlation-Id
          http_client: true               # optional: outgoing requests carry X-Correlation-Id
  ```

  It starts one id per main request (sub-requests share it), per console command and per received Messenger message,
  and clears it at `kernel.terminate`.

  **Inbound ids are off by default** (`inbound_headers: []`): every request gets a new id, so a value sent by a client
  never becomes the correlation id (your HTTP logger can still store it, as an upstream id). To adopt the id of an edge
  proxy, list the headers (`inbound_headers: [X-Correlation-Id, traceparent]`; a `traceparent` gives its trace-id). They
  are then read only from trusted proxies (`framework.trusted_proxies`, option `inbound_trusted_proxies_only`), which
  checks which machine opened the connection, not who wrote the header. **Your edge proxy MUST strip or overwrite these
  headers on requests from the internet**, otherwise clients choose the id their requests are recorded under, for
  example with nginx:

  ```nginx
  proxy_set_header X-Correlation-Id $request_id;   # overwrite with the proxy's own id
  proxy_set_header traceparent "";                 # or drop what the client sent
  ```

  Invalid values are ignored, never echoed.

**What the bundle does in each mode:**

| | Your provider (alias, `provider: false`) | The bundle's (`provider: true`) |
| --- | --- | --- |
| Request / console listeners | none registered | start and clear the id in `CorrelationIdHolder` |
| Messenger middleware, dispatch | stamps your provider's current id (none outside a unit of work) | stamps the current context |
| Messenger middleware, receive | steps aside: restoring the id is your provider's job | runs the handler under the stamped id (or a root id), ends it in a `finally` |
| Rows, log records, outgoing requests, e-mails | read your provider on every call | read the holder on every call |
| State kept by the bundle | none | the holder's context stack, emptied at every boundary and by `kernel.reset` |
| `inbound_headers`, `inbound_trusted_proxies_only`, `response_header_paths`, `messenger_child_ids` | **no effect**: inbound adoption, response headers and child ids (`caused_by`) are your provider's job | applied |

With your own provider, the host owns inbound adoption, the response header and Messenger child ids; implement
`CorrelationContextProviderInterface` to supply `caused_by` to the recorder and log records.
Your provider resets itself (for example `ResetInterface` + the `kernel.reset` tag, and its own terminate listener).
Binding your own provider while `provider: true` fails the container build.

**Header name.** Responses (`response_header_paths`), outgoing requests (`http_client`) and e-mails (`mailer`) use
`correlation.header_name` (default `X-Correlation-Id`; any HTTP token, e.g. `X-Request-Id`), so one id appears under
the same name everywhere. A header the caller already set under that name (any case) is kept.

**Messenger** (opt-in per bus): add the middleware to the buses that should carry the id.

```yaml
# config/packages/messenger.yaml
framework:
    messenger:
        buses:
            messenger.bus.default:
                middleware:
                    - nowo_audit_kit.correlation.messenger_middleware
```

On dispatch inside a unit of work it adds a `Nowo\CorrelationContract\Messenger\CorrelationIdStamp` with the current
context; a stamp you set is kept, and retries keep it. A message dispatched outside any unit of work gets no stamp. With
the bundle's provider, a received stamped message runs under the stamped id (restored afterwards, even when the handler
fails); with `correlation.messenger_child_ids: true` it runs under a new id with `caused_by` = the stamped id instead,
so each handled message is its own unit of work linked to its parent. A message without a stamp (a Scheduler tick, a
message dispatched outside any unit of work) runs under a fresh root id with `caused_by` null in both modes:
`caused_by` comes only from a parent stamp. A stamp that does not hold a valid id (a tampered transport message) counts
as no stamp.

Messages a handler dispatches with `DispatchAfterCurrentBusStamp` (domain events, the `doctrine_transaction` flow) are
stamped with the received message's context: the bundle moves its middleware in front of FrameworkBundle's
`dispatch_after_current_bus` on every bus that lists it (`CorrelationMiddlewareOrderPass`), so the context stays open
until the queued messages have been handled. With `default_middleware: false`, list it before
`dispatch_after_current_bus` yourself.

**Monolog** (when monolog/monolog 3 is installed; `correlation.monolog`, default true): records written inside a unit
of work get `extra.correlation_id` (and `extra.caused_by`).

**Outgoing HTTP** (`correlation.http_client: true`, needs symfony/http-client): `http_client` adds
`<header_name>: <current id>` unless the caller set that header.

**Outgoing e-mail** (`correlation.mailer: true`, needs symfony/mailer): every e-mail sent inside a unit of work gets
`<header_name>: <current id>` unless it already has it (a queued e-mail gets it when queued).

Both send your internal id to third parties (every API called, every e-mail recipient): enable them for services you
own, and never adopt inbound ids from the internet (see above), or a recipient could replay one.

### Changes (before → after)

Build a `ChangeSet` with the configured `Nowo\AuditKitBundle\Change\ChangeSetBuilder` service (or
`ChangeSet::between()` with the defaults) and pass it as the last argument of `record()`, `recordAndFlush()`,
`recordIds()` or `recordIdsAndFlush()` of `ActionLogRecorder`:

```php
$changes = $changeSetBuilder->between(
    ['title' => $old->title, 'status' => $old->status, 'smtp_password' => $old->smtpPassword, 'body' => $old->body],
    ['title' => $new->title, 'status' => $new->status, 'smtp_password' => $new->smtpPassword, 'body' => $new->body],
    ['title' => ChangeSet::PLAIN, 'status' => ChangeSet::PLAIN, 'smtp_password' => ChangeSet::SECRET, 'body' => ChangeSet::LONG_TEXT],
);
if (!$changes->isEmpty()) {
    $recorder->recordAndFlush('project.updated', $actor, null, ['project' => $name], $scope, $changes);
}
// changes = {"title": {"from": "Old", "to": "New"}, "smtp_password": {"changed": true}, "body": {"changed": true, "from_len": 120, "to_len": 140}}
```

| Entry | When |
| --- | --- |
| `{from, to}` | a `plain` / `public` field (values presented: dates ISO-8601, enums by value, `Stringable` as string, arrays such as `{label, id}` as given) |
| `{changed: true}` | a `secret` field: the fixed mask, never the value, a hash or a length (a `long_text` policy on a secret-looking or configured secret field is a secret too) |
| `{changed: true, from_len, to_len}` | a `long_text` field, or any string over `max_string_length` (500) characters |
| `{changed: true, truncated: true}` | a field cut because the set went over `max_bytes` (16 KB, measured on the unescaped UTF-8 JSON; the text a database stores can be larger, except in a binary JSON column); fields that do not fit even so are left out and `_truncated: true` is set |

Masking rules:

- With a policy (the third argument, your allowlist) only those fields are compared. A field whose name matches
  `secret_pattern` (default `password|passwd|passphrase|pwd|secret|token|key|dsn|credential|private|auth|cookie|session|bearer|otp|salt|signature|cvv`,
  case-insensitive) declared `plain` throws `UnsafeTraceableFieldException` (the message names the field, never a
  value): declare it `secret`, or `public` when the name only looks like a secret. Declared `long_text`, it is stored as
  a secret (no lengths).
- The pattern is a heuristic and masks generously (`auth` also matches `author`, `key` matches `issue_key`, `otp`
  matches `hotpot`): use `public` for such fields. A policy plus `secret_fields` is the safe path; the pattern is the
  safety net.
- Without a policy every top-level field is compared and secret-looking names are stored as secrets.
- `action_log.changes.secret_fields` are always stored as secrets, whatever the policy says.
- Keys of nested arrays that look like secrets are replaced by `[masked]`.
- Values are made storable: invalid UTF-8 (in values, keys and field names) is replaced, and NaN / INF floats become
  the strings `NaN`, `INF`, `-INF`, so a value never makes the JSON column fail at flush.
- `ChangeSet`'s constructor and `setChanges(array)` store what they are given (no masking, no cap): build sets with
  `ChangeSetBuilder` or `ChangeSet::between()`.

An empty set stores `null`. A set passed for an entity that does not implement `TraceableActionLogInterface` is dropped
with a warning (the warning does not contain the changes). Treat `changes` as personal data, like `context`. MySQL's
`JSON` type does not keep the key order of `changes`: read it as a map.

### Reading by correlation id

`ActionLogCriteria(correlationId: ...)` filters every read (`findByCriteria()`, `countByCriteria()`,
`pageByCriteria()`, the reader port) byte for byte, also under a case-insensitive collation. `ActionLogView` carries
`correlationId`, `causedBy` and `changes`. On an entity without the column the filter matches nothing.

### Timeline contract

`Nowo\AuditKitBundle\Timeline\TimelineSourceInterface` lets any package contribute entries to a history page:
`page(TimelineSubject $subject, TimelineCriteria $criteria, ?TimelineCursor $after, int $limit): list<TimelineEvent>`.
Services implementing it are tagged `nowo_audit_kit.timeline_source` when autoconfigured. `TimelineMerger::page()` asks
every source for `limit + 1` entries and merges them newest first (ties: source name, then each source's own order),
with a stable keyset cursor (`TimelineCursor`, `toToken()` / `fromToken()`). A source applies its own visibility rules
and returns `[]` for a subject type it does not know; `TimelineCursor::boundFor($sourceName)` tells it which entries
come after the cursor.

The action log contributes through `ActionLogTimelineSource` (subject types `user`, `scope`, `correlation`). It applies
no permission of its own. The subject `correlation` re-checks every row's id with `===` but reads every scope that
shares it: keep it for operators. **Tenant-facing views** use `TimelineSubject('scope', $tenant)` with
`TimelineCriteria(correlationId: $id)`.

Pages are stable (no entry repeated or skipped) when every source honours `boundFor()` at the precision and in the
timezone it stores. The action log stores whole seconds in the server's timezone: it converts a cursor to that timezone
and treats a cursor with a fraction of a second (another source's) as just after its whole second.

```php
$page = $timelineMerger->page(new TimelineSubject('scope', $projectUuid), new TimelineCriteria(kinds: ['task.updated']), TimelineCursor::fromToken($cursorParam ?? ''), 50);
```

### Worker mode

FrankenPHP worker mode with the kernel kept alive and no services resetter, and Messenger consumers: the only state is
the context stack of `CorrelationIdHolder`, emptied when a main request starts, at `kernel.terminate`, after every
received message (`finally`) and by `kernel.reset`, and bounded in depth. Every other new service is stateless and asks
the provider on every call. The recorder sets the id on the entity it persists (no extra query).

`messenger:consume` without `--no-reset` resets services after each message, the holder included: log lines the
worker writes between messages then carry no id (the messages themselves do).

## Hash chain (since 2.3)

Opt-in tamper evidence for the action log: `nowo_audit_kit.sealing.enabled: true`, then
`doctrine:migrations:diff` (the three chain tables are added to the generated schema). Full reference, including the
canonical form: [SEALING.md](SEALING.md). Options: [CONFIGURATION.md](CONFIGURATION.md#hash-chain-since-23).

Schedule three commands (cron or Symfony Scheduler; or dispatch `SealAuditChainMessage` / `VerifyAuditChainMessage`):

```bash
bin/console nowo:audit-kit:seal          # every minute (single run, never waits)
bin/console nowo:audit-kit:verify --from=1   # nightly, whole chain; --anchor=<file> checks a stored anchor
bin/console nowo:audit-kit:anchor        # daily: prints the signed head anchor as JSON
```

Hosts inject the ports (they resolve to a no-op while sealing is off):

```php
use Nowo\AuditKitBundle\Seal\AuditCheckpointWriterInterface;
use Nowo\AuditKitBundle\Seal\AuditRedactorInterface;

// Before deleting log rows yourself (the bundle's purge command already does this):
$checkpoints->checkpoint('project_history_clear', $userId, fn (callable $keepAlive): int => $repository->deleteForScope($scope));

// Erasure: rewrite the personal fields and name the rows in one transaction; before deleting a user, redact its rows.
$redactor->redact($touchedIds);
$redactor->redactInvolving($userId);
```

Listen to `AuditChainBrokenEvent` to alert someone, `AuditChainVerifiedEvent` to store the last result and
`AuditChainAnchoredEvent` to copy the anchor outside the database.

## Overriding templates

The bundle registers the Twig namespace **`@NowoAuditKitBundle/`** (REQ-TWIG-002; same string as the bundle class and the `NowoAuditKitBundle` translation domain). **`TwigPathsPass`** maps **`templates/bundles/NowoAuditKitBundle/`** with **`prependPath()`** when that folder exists, then registers the bundle **`src/Resources/views`** path with **`addPath()`**, so application copies are always tried before vendor templates. Registration is unconditional whenever Twig is installed (it is a runtime requirement); there is no flag in [CONFIGURATION.md](CONFIGURATION.md) and no entry is needed in `config/packages/twig.yaml`.

**Overridable templates (`<subpath>`):**

| `<subpath>` | Purpose |
| ----------- | ------- |
| `action_log/_timeline.html.twig` | Read-only list of action-log rows (actor, subject, action label, context, IP, date) with `nowo-ui-*` classes and `nowo-audit-timeline__*` hooks. |
| `action_log/_avatar.html.twig` | *(1.11)* The 24 px actor / subject avatar of the timeline (UiKit's avatar markup and classes). |

**Override vs upgrade.** Choose the shallowest depth that does the job:

| Depth | How | On bundle upgrade |
| ----- | --- | ----------------- |
| Preferred — no Twig fork | Pass the [timeline variables](#timeline-partial) (`translation_domain`, `*_key`, `action_prefix`, `show_ip`, `show_context`, `date_format`, …) and style the `nowo-ui-*` / `nowo-audit-timeline__*` classes in your CSS. | Vendor fixes apply automatically. |
| Wrapper | Include the partial from your own template and add markup around it. | Vendor fixes apply automatically. |
| Full-file override | Copy the file to `templates/bundles/NowoAuditKitBundle/<subpath>`. | That `<subpath>` is frozen. |

**Freeze rule:** an application file at the override path **always wins** and will **not** pick up vendor changes for that path until you remove or merge it. Prefer the variables and CSS hooks above when you want upgrades to keep applying.

**Procedure (app):**

1. Take the `<subpath>` from the table above (path relative to the bundle views root `src/Resources/views`).
2. Create **`templates/bundles/NowoAuditKitBundle/<subpath>`** in your project, e.g. `templates/bundles/NowoAuditKitBundle/action_log/_timeline.html.twig`.
3. Clear the Twig / Symfony cache in dev if needed: **`php bin/console cache:clear`**.
4. Treat the copy as a fork: it will not change when the bundle ships a new version of that `<subpath>`.

**Recovering upstream after a freeze:** delete (or rename aside) the application file, clear the cache, and re-apply only the customisations you still need through variables or CSS. Diff your copy against `vendor/nowo-tech/audit-kit-bundle/src/Resources/views/<subpath>` before re-copying.

Renaming or removing a `<subpath>` listed above is a breaking change and is announced in [UPGRADING.md](UPGRADING.md). The legacy namespace `@NowoAuditKit/` (Symfony's automatic bundle namespace) still resolves the same files but is deprecated; use `@NowoAuditKitBundle/`.

## Doctrine migrations

After adding traits or columns:

```bash
php bin/console make:migration
php bin/console doctrine:migrations:migrate
```

Recommended column types:

- Timestamps: `datetime_immutable` (or match `timestamp_type` in config)
- Blame: `ManyToOne` to your user entity, nullable, `onDelete: SET NULL`

## Behaviour summary

| Event | Timestamps | Blame |
| ----- | ---------- | ----- |
| `prePersist` | sets `createdAt` and `updatedAt` | sets `createdBy` and `updatedBy` |
| `preUpdate` | refreshes `updatedAt` only | refreshes `updatedBy` only |
| No authenticated user | timestamps use `default_profile` | blame fields remain `null` |
| Authenticated user not in any profile | timestamps use `default_profile` | blame fields remain `null` |

## Using it from a DDD / hexagonal application

**Layer:** infrastructure. AuditKit fills persistence fields from Doctrine lifecycle events: timestamps, blame and
the public UUID. It also ships SQL helpers (`SqlLike`, `SqlFulltext`, `KeysetDelete`). The action log is optional;
its table and entity belong to your application, and the bundle provides the mapped superclass, recorder,
repository and timeline partial.
It dispatches no Symfony events and owns no tables.

Both paths are supported. The standard one is the zero-config default; the DDD one is opt-in (since 1.14) and needs
no bundle type, no Doctrine attribute and no user entity in your domain.

| | Standard Symfony host (default) | DDD / hexagonal host (opt-in) |
| --- | --- | --- |
| Opt a class in | `AuditableTrait` / interfaces / `#[Auditable]` | `auditable_entities` (class, parent or marker interface of your own) |
| Mapping | attributes from the traits | your own XML; trait field lists below |
| Blame value | `ManyToOne` to `user_class` (`blame_mode: reference`) | user id string in a plain column (`blame_mode: id`), no `user_class` |
| Action log entity | extends `AbstractActionLog` (actor / subject relations) | extends `AbstractIdActionLog` (`actor_id` / `subject_id` id columns, no foreign key) |
| Superclass mapping | attributes (`action_log.mapping: attribute`) | shipped XML (`action_log.mapping: xml`) |
| Recording | `ActionLogRecorderInterface::record($action, $user, $subject)` | `ActionLogIdRecorderInterface::recordIds($action, $actorId, $subjectId)` |
| Listing / counting | `ActionLogRepository` (or `ActionLogReaderInterface`) | `ActionLogReaderInterface` (snapshots, keyset cursor), since 2.1 |
| Who is acting | Symfony Security token (`CurrentUserResolverInterface`, default) | your `CurrentActorProviderInterface` returning an `AuditActor` (id + profile name), since 1.15; no Symfony Security needed |
| Blame port | `BlameValueResolverInterface` (Doctrine reference) | `BlameIdResolverInterface` (id string, no `ObjectManager`), since 1.15 |
| Entity managers | the default one | any (a dedicated one: `register_mapping: false`) |
| `recordAndFlush()` | flushes the entity manager (`action_log.flush_mode: host`, default) | `action_log.flush_mode: isolated` writes only the row |

### Standard host

Zero config beyond `user_class`, and unchanged by 1.15:

- Apply the traits (`TimestampableTrait`, `BlameableTrait`, `PublicUuidTrait`, `CreatedAtImmutableTrait`) to your
  Doctrine entities, extend `AbstractActionLog`, and record with user entities.
- The current user comes from the Symfony Security token; blame is a Doctrine reference to `user_class`.
- `recordAndFlush()` flushes the entity manager of the action log class, as before (see
  [the flush mode](#action-log-flush-mode-since-115) to write only the row).

### DDD host

Opt-in (since 1.14; framework-free ports since 1.15):

```yaml
# config/packages/nowo_audit_kit.yaml
nowo_audit_kit:
    blame_mode: id                 # createdBy / updatedBy = current user's getId() as a string
    # user_class is optional now; set a class or an interface to restrict which security users are blamed
    auditable_entities:
        - App\Domain\Invoice\Invoice
    action_log:
        entity_class: App\Infrastructure\Persistence\AuditEntry
        mapping: xml
```

```php
// Plain PHP: no bundle type, no Doctrine attribute.
final class Invoice
{
    private ?\DateTimeImmutable $createdAt = null;
    private ?\DateTimeImmutable $updatedAt = null;
    private ?string $createdBy = null;   // user id
    private ?string $updatedBy = null;

    public function setCreatedAt(\DateTimeImmutable $at): void { $this->createdAt = $at; }
    public function setUpdatedAt(\DateTimeImmutable $at): void { $this->updatedAt = $at; }
    public function setCreatedBy(?string $id): void { $this->createdBy = $id; }
    public function setUpdatedBy(?string $id): void { $this->updatedBy = $id; }
    // getters…
}

// Infrastructure: the action log row, users by id.
class AuditEntry extends \Nowo\AuditKitBundle\ActionLog\AbstractIdActionLog
{
}
```

```xml
<!-- config/doctrine/Invoice.orm.xml -->
<entity name="App\Domain\Invoice\Invoice" table="invoice">
    <id name="id" type="string" length="36"/>
    <field name="createdAt" type="datetime_immutable" column="created_at" nullable="true"/>
    <field name="updatedAt" type="datetime_immutable" column="updated_at" nullable="true"/>
    <field name="createdBy" type="string" column="created_by" length="64" nullable="true"/>
    <field name="updatedBy" type="string" column="updated_by" length="64" nullable="true"/>
</entity>

<!-- config/doctrine/AuditEntry.orm.xml: the superclass columns come from the bundle's XML -->
<entity name="App\Infrastructure\Persistence\AuditEntry" table="audit_entry">
    <indexes>
        <index name="idx_audit_entry_actor_created" columns="actor_id,created_at"/>
        <index name="idx_audit_entry_subject_created" columns="subject_id,created_at"/>
    </indexes>
</entity>
```

```php
final class DoctrineAuditTrail implements AuditTrail   // your own port
{
    public function __construct(private ActionLogIdRecorderInterface $recorder) {}

    public function record(string $action, ?UserId $actor, ?UserId $subject, array $context = []): void
    {
        $this->recorder->recordIds($action, $actor?->toString(), $subject?->toString(), $context);
    }
}
```

- Ids are normalised by `Nowo\AuditKitBundle\Model\ReferenceId`: ints, strings, Symfony `Uuid` / `Ulid`, or objects
  whose `getId()` returns one of those (or a `Stringable` id value object). Any other object, including a security
  user without `getId()` such as `InMemoryUser`, means "no user": an object's own `__toString()` is never used, so
  the user identifier (often an e-mail address) is never written. `null`, `''`, `'0'`, zero and negative ints also
  mean "no user". Values are stored verbatim (no trim, no case folding).
- A `Stringable` id value object passed **directly** (`setActorId(new UserId('u-42'))`, `recordIds($userId)`, a
  criteria filter) also means "no actor", silently: pass `$userId->toString()` (or the user object whose `getId()`
  returns it). The same value object returned by a user's `getId()` is accepted, for the action log and for
  `blame_mode: id`.
- `recordIds()` also works on the standard path: the ids become Doctrine references to the actor / subject target
  entity. `record()` with an `AbstractIdActionLog` class throws a `LogicException` pointing to `recordIds()`.
- `ActionLogRepository` (`new ActionLogRepository($registry, AuditEntry::class)` or a subclass) filters by the stored
  ids; user objects passed to `ActionLogCriteria` are turned into their id. Both superclasses implement
  `ActionLogEntryInterface` (`getActorId()` / `getSubjectId()` exist on `AbstractActionLog` too).
- The timeline partial prints the actor / subject id for id-mode rows (override it to show names) and resolves no
  avatar for them.
- Several entity managers: keep `register_mapping: false` and add the bundle mapping yourself (type `xml`, dir
  `vendor/nowo-tech/audit-kit-bundle/src/Resources/config/doctrine/action_log`, prefix
  `Nowo\AuditKitBundle\ActionLog`).

**Framework-free ports (since 1.15)**

With `blame_mode: id` the audit listener reads two ports that use no Symfony or Doctrine type. Your domain supplies
the actor; Symfony Security is not required.

| Port | Default | What it decides |
| --- | --- | --- |
| `Nowo\AuditKitBundle\Security\CurrentActorProviderInterface` | `SecurityCurrentActorProvider` (adapts the Symfony Security user, same rules as 1.14) | who is acting: `currentActor(): ?AuditActor` (id + profile name; null = guest) |
| `Nowo\AuditKitBundle\Blame\BlameIdResolverInterface` | `ActorIdBlameIdResolver` (the actor id) | the id written into `created_by` / `updated_by`: `resolveBlameId(ProfileSettings, ?AuditActor): ?string` |

```php
use Nowo\AuditKitBundle\Security\AuditActor;
use Nowo\AuditKitBundle\Security\CurrentActorProviderInterface;

final class AuditActorAdapter implements CurrentActorProviderInterface   // infrastructure
{
    public function __construct(private CurrentUserContext $context) {}   // your own application port

    public function currentActor(): ?AuditActor
    {
        $user = $this->context->currentUserId();                          // ?UserId

        return $user === null ? null : new AuditActor($user->toString()); // profile: null = default_profile
    }
}
```

```yaml
# config/services.yaml
services:
    Nowo\AuditKitBundle\Security\CurrentActorProviderInterface: '@App\Infrastructure\Audit\AuditActorAdapter'
```

- `AuditActor::$profile` names a `nowo_audit_kit.profiles` entry (for example an `import` profile with
  `blameable: false` for batch jobs); null selects `default_profile`; an unknown name throws
  `UnknownProfileException`.
- `AuditActor::$id` follows the `ReferenceId` rules (`''` and `'0'` mean "not blamed").
- Read the actor per call: the listener is a shared service in FrankenPHP worker mode.
- Without your alias, the defaults write exactly what 1.14 wrote (tested for equivalence).
- With `blame_mode: reference` (the standard path) your `CurrentActorProviderInterface` selects the profile, but the
  blame reference is still built from `CurrentUserResolverInterface` (the security user). If you alias only the actor
  port, keep the two in agreement (same person, a profile whose `user_class` that user is an instance of), or alias
  `CurrentUserResolverInterface` / `BlameValueResolverInterface` as well. With `blame_mode: id` the actor port alone
  is enough.
- In id mode, since 2.0 the container build fails while the twin keeps its default when you override
  `BlameValueResolverInterface` (an alias, a service under its id or a decorator) or `CurrentUserResolverInterface`
  (an alias or a service under its id), attributes such as `#[AsAlias]` / `#[AsDecorator]` included. Alias
  `CurrentActorProviderInterface` / `BlameIdResolverInterface` instead (see [UPGRADING](UPGRADING.md#to-200)). A
  decorator of `CurrentUserResolverInterface` stays allowed: the default actor provider reads it.

**Mapping the traits in XML**

A trait cannot carry its own XML mapping. If you keep a trait on an XML-mapped entity, map its private properties in
the entity's `.orm.xml` (columns as the default `underscore_number_aware` naming strategy names them):

| Trait | XML |
| --- | --- |
| `TimestampableTrait` | `<field name="createdAt" type="datetime_immutable" column="created_at" nullable="true"/>` and the same for `updatedAt` / `updated_at` |
| `CreatedAtImmutableTrait` | `<field name="createdAt" type="datetime_immutable" column="created_at"/>` |
| `PublicUuidTrait` | `<field name="uuid" type="string" column="uuid" length="36"/>` (add `unique="true"` to look rows up by it) |
| `BlameableTrait` | `<many-to-one field="createdBy" target-entity="Nowo\AuditKitBundle\Model\AuditUserInterface"><join-column name="created_by_id" referenced-column-name="id" on-delete="SET NULL"/></many-to-one>` and the same for `updatedBy` / `updated_by_id` |

With `blame_mode: id`, skip `BlameableTrait` (its properties are typed `?object`) and declare `?string` id columns.

### Action log flush mode (since 1.15)

Since 2.0 `recordAndFlush()` / `recordIdsAndFlush()` write **only the new row** (`flush_mode: isolated`, the default,
REQ-ARCH-001 rule 6): your pending changes stay pending until you flush them yourself.

- The row is written through a short-lived entity manager of the bundle (same connection, configuration and event
  manager), which is flushed, cleared and closed in the call. Your pending inserts, updates and removals are neither
  flushed nor cleared; your entity manager stays open, and the entities it holds stay managed by it.
- Inside a transaction you opened on the same connection, the row commits or rolls back with it.
- Actor / subject entities must already be stored and managed by your entity manager (they are referenced by id). A
  new user, a persisted user not flushed yet (also with an assigned id such as a UUID) or a detached one throws a
  `LogicException`. The returned row is detached.
- **Your own associations (since 2.0).** A to-one association of your action log class (an `owner`, a `tenant`, set by
  your subclass or by one of your Doctrine listeners) may hold an entity of your entity manager: the row stores its id
  as a reference, and your instance is neither written nor detached. The entity must be stored already; one that is
  persisted but not flushed throws a `LogicException`, and so does one whose row was deleted after you loaded it.
  Do not map `cascade: ['persist']` on these associations: the bundle's entity manager would insert your entity again,
  so it is refused with a `LogicException` before anything is written (the ORM's "configure cascade persist" hint does
  not apply here). Associations set in `preFlush` / `onFlush` listeners are not converted (the ORM refuses them).
- **Transactions and savepoints.** If the isolated flush fails while a transaction you opened on the same connection
  is active, the nested transaction is rolled back. On DBAL 3 without savepoints this marks your outer transaction
  rollback-only: its commit then fails. Enable savepoints (`doctrine.dbal.connections.<name>.use_savepoints: true`;
  always on with DBAL 4) so only the action log write is rolled back. The bundle does not change your connection
  settings.
- `record()` / `recordIds()` never flush: persist the row and flush with your own changes.
- **Lock conflicts (since 1.17).** Outside a transaction a deadlock or serialization failure of the isolated write is
  replayed at most twice; a conflict that remains is thrown as `ConcurrencyConflict` (`CONFLICT_001`). A failed audit
  write is never swallowed: see
  [A failed audit write and the host action](CONCURRENCY.md#a-failed-audit-write-and-the-host-action).

#### Flushing your changes with the row (`flush_mode: host`)

The 1.x default stays available as an explicit choice, with no notice:

```yaml
nowo_audit_kit:
    action_log:
        flush_mode: host
```

`*AndFlush()` then flush the entity manager that maps the action log class, with every pending change of your unit of
work, as 1.x did. The row commits or fails with your changes (see
[A failed audit write and the host action](CONCURRENCY.md#a-failed-audit-write-and-the-host-action)).

#### A change that relied on the action log flush

With the isolated default, code that changes an entity and then calls `*AndFlush()` without its own `flush()` loses
that change silently: nothing fails, the change is simply never written. Typical case: a removal done just before an
action is recorded, such as dropping a sync schedule when a board is unlinked:

```php
$em->remove($schedule);                                   // never flushed in 2.0
$actionLog->recordAndFlush('board.unlinked', $user, null, ['board' => $board->getUuid()]);
```

Flush your own changes first (or record with `record()` and flush once yourself):

```php
$em->remove($schedule);
$em->flush();
$actionLog->recordAndFlush('board.unlinked', $user, null, ['board' => $board->getUuid()]);
```

Or keep `flush_mode: host`. 1.18 reported each such place as a host-flush probe line ("Your pending changes to App\X
were flushed by NowoAuditKitBundle; 2.0 no longer does."); see [UPGRADING](UPGRADING.md#to-200).

**Your security user is not the Doctrine user entity (since 1.12)**

Blame is computed by two ports, both overridable by alias. The defaults keep the behaviour of earlier versions.

| Port | Default | What it decides |
| --- | --- | --- |
| `Nowo\AuditKitBundle\Security\CurrentUserResolverInterface` | `CurrentUserResolver` (Symfony token storage, worker-safe) | who is acting (`resolve(): ?UserInterface`) |
| `Nowo\AuditKitBundle\Blame\BlameValueResolverInterface` | `EntityReferenceBlameValueResolver` (reference to the user when it is an instance of the profile `user_class`, else `null`) | the value written into `created_by` / `updated_by` (`resolve(ProfileSettings, ObjectManager): mixed`) |

- Firewall user is a wrapper / DTO exposing the user's id through `getId()`: alias the opt-in
  `SecurityUserIdBlameValueResolver`. It writes `getReference($userClass, $user->getId())`, so the blame relation and
  `BlameableTrait` stay unchanged.

```yaml
# config/services.yaml
services:
    Nowo\AuditKitBundle\Blame\BlameValueResolverInterface: '@Nowo\AuditKitBundle\Blame\SecurityUserIdBlameValueResolver'
    Nowo\AuditKitBundle\Blame\SecurityUserIdBlameValueResolver:
        arguments:
            $acceptedUserClasses: ['App\Infrastructure\Security\SecurityUser']
```

  - It trusts `getId()` as the **default profile's** `user_class` id (a wrapper never matches a profile). Set
    `$acceptedUserClasses` to the wrapper classes that carry that id: with an empty list any security user is
    accepted, so in a multi-profile application or behind another user provider (API keys, OAuth clients) a user
    whose id collides would be blamed as another person.
  - `null`, `''`, `'0'`, zero and negative ids are not blamed. Id objects (Symfony `Uuid` / `Ulid`, value objects)
    are passed to `getReference()` as they are.
  - An id with no user row (deleted user, stale session) makes the flush fail where the blame foreign key is
    enforced (`BlameableTrait`'s `created_by_id` / `updated_by_id`); without a foreign key the dangling id is stored.
- Actor outside the firewall (a Messenger worker replaying the command's initiator, impersonation): implement
  `CurrentUserResolverInterface` and alias it. In FrankenPHP worker mode decorate the default `CurrentUserResolver`
  rather than replacing it: it is what ignores a token left over from a previous request. The resolved user also
  selects the profile.
- No Doctrine user entity at all: set `blame_mode: id` (since 1.14, see above), or implement
  `BlameValueResolverInterface` and return your own value, with `fields.created_by` / `fields.updated_by` pointing at
  properties whose setters accept it. `BlameableInterface` / `BlameableTrait` keep `?object`, so use your own
  properties in that case.

**Integration points**

- Ports: `CurrentActorProviderInterface`, `BlameIdResolverInterface` (since 1.15, framework-free),
  `CurrentUserResolverInterface`, `BlameValueResolverInterface`, `ActionLogRecorderInterface` (since 1.12),
  `ActionLogIdRecorderInterface` (since 1.14), `ActionLogAvatarResolverInterface` (avatar URLs for the timeline).
- Value object: `AuditActor` (since 1.15).
- Contracts: `TimestampableInterface`, `BlameableInterface`, `AuditableInterface`, `PublicUuidInterface`.
- Query object: `ActionLogCriteria`. It accepts user entities or ids for `actor`, `subject` and `involving`.
- Config: `blame_mode` (since 1.14), `profiles.*` (`user_class`, `fields`, `blameable`, `timestampable`,
  `timestamp_type`), `action_log.*` (`mapping: xml` since 1.14, `register_mapping: false` to map the superclass yourself,
  `flush_mode` since 1.15, `isolated` by default since 2.0), `auditable_entities` (since 1.13) and `#[Auditable]`
  (`attribute_opt_in`, `true` by default since 2.0) to opt a class in without a bundle interface or trait,
  `#[Auditable(enabled: false)]` to opt out.

**Known limitations**

- `blame_mode` is global: every profile writes either entity references or ids.
- The reference path (`blame_mode: reference`) still uses `CurrentUserResolverInterface` and
  `BlameValueResolverInterface` (Symfony `UserInterface`, Doctrine `ObjectManager`) for blame; the framework-free
  ports drive the id path. `CurrentActorProviderInterface` selects the profile on both paths.
- `action_log.flush_mode` defaults to `isolated` since 2.0: `*AndFlush()` never flush your pending changes. Set
  `flush_mode: host` to keep the 1.x behaviour.
- No events are dispatched when audit fields are written or an action is recorded.
- `#[Auditable]` alone opts a class in (`attribute_opt_in` defaults to `true` since 2.0); set `attribute_opt_in: false`
  to ignore it and list classes in `auditable_entities` instead.
- The action log row id is an auto-increment integer (an internal key of the log; user references are strings).

## Related bundles

- [`nowo-tech/user-kit-bundle`](https://github.com/nowo-tech/UserKitBundle) — account state / presence
- [`nowo-tech/auth-kit-bundle`](https://github.com/nowo-tech/AuthKitBundle) — authentication flows

Audit Kit Bundle is independent; it needs Symfony Security when blame fields should be populated, and a resolvable `user_class` entity only on the default `blame_mode: reference` path.
