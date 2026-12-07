# Errors and the exception catalogue

When a request goes wrong, JSON:API responds with a document carrying `errors`
instead of `data`. In `haddowg/json-api` you produce one the same way you signal
any failure in PHP: you **throw a typed exception** anywhere downstream. The
outermost [`ErrorHandlerMiddleware`](middleware.md) catches it, turns it into an
[`ErrorResponse`](responses.md), and renders a spec-compliant error document whose
HTTP status is the one the exception declares. You almost never assemble an error
document by hand. This page covers how errors propagate, the alternative
return-an-error path, the generic 500 for unexpected failures, and the full typed
exception catalogue.

## The model: throw a typed exception

Every failure the library knows about is a typed exception carrying its own
JSON:API error data and HTTP status. Throwing one is enough — the
[error handler](middleware.md) reads the data off it and renders the document:

```
throw SomeJsonApiException
   → ErrorHandlerMiddleware catches it (outermost in the chain)
      → ErrorResponse::fromException($exception)
         → a JSON:API error document (HTTP status from the exception)
```

Because the error handler wraps the whole chain, this works from anywhere
downstream — a middleware, your data adapter, your handler, a serializer, a
hydrator. The library's own request parsing, content negotiation, and hydration
throw these same exceptions, so a malformed request renders as a proper error
document with no code on your part. In the worked
[`MusicCatalogHandler`](../examples/music-catalog/src/Handler/MusicCatalogHandler.php)
a missing resource is just a throw:

```php
use haddowg\JsonApi\Exception\ResourceNotFound;

$model = $this->repository->fetchOne($type, $id);
if ($model === null) {
    return ErrorResponse::fromException(new ResourceNotFound()); // → 404 error document
}
```

Every typed exception implements
[`Exception\JsonApiExceptionInterface`](#the-contract), which exposes the error
*data* (`getErrors(): list<Error>`) and the HTTP status (`getStatusCode(): int`).
`ErrorResponse::fromException()` reads both, so throwing carries everything the
document needs.

## The alternative: return an error from a handler

A handler may **return** an `ErrorResponse` instead of throwing — both reach the
same renderer. `fromException()` wraps a typed exception; `fromErrors()` builds the
document from `Schema\Error\Error` value objects you construct by hand:

```php
use haddowg\JsonApi\Response\ErrorResponse;
use haddowg\JsonApi\Schema\Error\Error;
use haddowg\JsonApi\Schema\Error\ErrorSource;

return ErrorResponse::fromException(new ResourceNotFound());

return ErrorResponse::fromErrors(
    new Error(
        status: '422',
        code: 'TITLE_TAKEN',
        title: 'Validation failed',
        detail: 'A playlist with this name already exists.',
        source: ErrorSource::fromPointer('/data/attributes/name'),
    ),
);
```

A returned `ErrorResponse` is rendered by the operations adapter like any other
[response value object](responses.md); a thrown exception is rendered by the error
handler. Use whichever reads better at the call site — **throw** for "stop here,
this is wrong" (it short-circuits the call stack), **return** for "this branch
produces an error" alongside the success branches. The `MusicCatalogHandler` does
both: it `return`s `ErrorResponse::fromException(new ResourceNotFound())` from its
read/write arms (the error sits beside the `DataResponse` returns), and it `throw`s
the relationship-mutation `403`s deep inside a helper where unwinding the stack is
the point.

When `fromErrors()` carries errors that share one HTTP status, that status is used;
a mix is rounded to the nearest applicable class (e.g. a `422` and a `400` round to
`400`). `fromException()` always uses the status the exception declares.

## Building an `Error` by hand

[`Schema\Error\Error`](concepts.md#errors) is a construct-only, immutable value
object. Every member is optional per the spec; an absent string member is the
empty string and an absent structured member is `null`, and each is omitted from
the rendered document. Use named arguments:

| Member | Type | Purpose |
|---|---|---|
| `id` | `string` | A unique identifier for this occurrence of the problem. |
| `status` | `string` | The HTTP status as a string (`'422'`). |
| `code` | `string` | An application-specific error code. |
| `title` | `string` | A short, human-readable summary that does not vary per occurrence. |
| `detail` | `string` | A human-readable explanation specific to this occurrence. |
| `source` | `?ErrorSource` | Locates the cause in the request (see below). |
| `links` | `?ErrorLinks` | An `about`/`type` link for the error. |
| `meta` | `array<string, mixed>` | Non-standard meta-information. |
| `context` | `array<string, scalar\|Stringable>` | Occurrence values interpolated into the `title`/`detail` templates — internal, never serialized. See [Localizing and overriding error copy](#localizing-and-overriding-error-copy). |

The `source` member points at the part of the request that caused the error. It
has three mutually exclusive constructors — pick the one matching where the cause
lives:

| Constructor | Member emitted | Locates the cause in |
|---|---|---|
| `ErrorSource::fromPointer('/data/attributes/name')` | `pointer` | the request **document body** (a JSON Pointer, RFC 6901) |
| `ErrorSource::fromParameter('filter[genre]')` | `parameter` | a **query parameter** |
| `ErrorSource::fromHeader('Accept')` | `header` | a request **header** |

## Rendering errors outside the request lifecycle

Sometimes an error body has to be built where no `Server` and no request are at
hand: a queue worker reporting a failed job, a webhook payload, a test fixture, or
a framework hook that answers before any JSON:API route has matched.
`Response\ErrorRenderer` turns errors into the JSON:API array with no server:

```php
use haddowg\JsonApi\Response\ErrorRenderer;
use haddowg\JsonApi\Schema\JsonApiObject;

ErrorRenderer::error($error);                       // one error object
ErrorRenderer::document([$error, $other]);          // ['errors' => [...]]
ErrorRenderer::document($exception, new JsonApiObject()); // adds "jsonapi": {"version": "1.1"}
ErrorRenderer::status($exception);                  // the HTTP status, here the exception's own
```

`document()` takes a list of `Error`s or any `JsonApiExceptionInterface`, plus
optional `jsonapi`, `meta` and `links` members. The `jsonapi` member is left out
unless you pass a `JsonApiObject`. Both methods also take an optional
`ErrorMessageResolverInterface` and a base URI. The output is what an
`ErrorResponse` renders for the same input: `{placeholder}` tokens are filled from
each error's `context`, the resolver replaces `title` and `detail` by `code`, error
links bind to the base URI unless they pinned their own, and the top-level members
come out in the same order. `status()` follows the same rules as a response: an
exception's declared status, the shared status of errors that agree, or the
nearest status class for a mix.

`error()` returns `[]` for an error with no members, which encodes as a JSON array.
Inside `document()` such an error is still rendered as `{}`.

Use it only where the lifecycle can't reach. Inside a JSON:API request, throw the
exception or return an `ErrorResponse`, so the server's resolver, base URI and
`jsonapi` member apply without you passing them. That includes authentication and
authorization failures. A firewall or auth guard should throw (or let the framework
raise its own security exception) and leave the adapter to render it, as described
under [Authentication & authorization](#authentication--authorization), rather than
build the body itself.

## Localizing and overriding error copy

Every error's `title` and `detail` are **message templates** resolved at render
time. By default an error renders its own inline copy — the English catalogue — so
nothing changes until you bind a resolver. Bind one on the `Server` to localize or
rebrand the copy per error `code`:

```php
use haddowg\JsonApi\Schema\Error\ErrorMessageResolverInterface;

$server = Server::make()->withErrorMessageResolver(
    new class implements ErrorMessageResolverInterface {
        public function title(string $code): ?string
        {
            return ['RESOURCE_NOT_FOUND' => 'Introuvable'][$code] ?? null;
        }

        public function detail(string $code): ?string
        {
            return [
                'MEDIA_TYPE_UNSUPPORTED' => "Le type de média '{mediaType}' n'est pas supporté.",
            ][$code] ?? null;
        }
    },
);
```

The resolver is consulted once per error, keyed by its stable `code`. It returns a
(possibly localized) **template**, or `null` to keep that slot's default — so a
partial translation degrades gracefully per slot. The render layer then interpolates
the error's **context** into the template: a `{placeholder}` token is replaced by the
matching `context` value (a media type, an id — the occurrence-specific, locale-
invariant parameters each catalogue exception supplies), PSR-3 style. A token with no
matching key is **left literal** — the render path never throws.

Only the human copy is resolvable. An error's `code` and `status` are the machine and
HTTP contract and are **never** overridden — the interface exposes only `title` and
`detail`. And the resolver is applied **uniformly** to every error in the response, so
a coded error an integration builds itself — for example a validator's `422` whose
`title` is `Unprocessable Entity` under code `VALIDATION_FAILED` — is localized through
the same seam, with nothing special-cased.

> **This is core's whole job here.** Locale *negotiation* — turning an
> `Accept-Language` header into the current locale — is the framework's concern, not
> core's. A framework integration binds a thin resolver over its own translator
> (`lang/errors.php`, `translations/errors.*.yaml`), which is already locale-aware, and
> core interpolates whatever template that translator returns. See the
> [Symfony](https://github.com/haddowg/json-api-symfony) and
> [Laravel](https://github.com/haddowg/json-api-laravel) integrations.

### Which placeholders a code offers

The available `{placeholder}` names are the keys of each error's `context`. The
catalogue populates context for the dynamic parameters in its messages — for
`MEDIA_TYPE_UNSUPPORTED`, `{mediaType}` and `{header}`; for a relationship prohibition,
`{relationship}`; for an unrecognized filter, `{filter}` — so a translated template can
reference them. An error whose detail is caller-supplied or built from a list carries
no such parameters: its title still localizes, and its detail can still be overridden
with a static string.

Each code publishes its own placeholder shape on its **descriptor**, which is the
authoritative list to write a template against:

```php
use haddowg\JsonApi\Exception\ErrorCatalog;
use haddowg\JsonApi\Exception\InclusionDepthExceeded;

InclusionDepthExceeded::describe()->context;
// ['paths' => ErrorContextType::Str, 'maxDepth' => ErrorContextType::Integer]

foreach (ErrorCatalog::core()->descriptors() as $descriptor) {
    // $descriptor->code => array_keys($descriptor->context)
}
```

Deliberately, none of this reaches the generated [OpenAPI document](openapi.md). Context is
interpolated into `title` and `detail` before the response is sent and never appears on the
wire, so a document describing what a client receives has nothing to say about it. The
placeholders are a PHP-side authoring API and live here, where you are writing the
replacement templates.

### Date messages and their own keys

A value that is not the date it should be has one message per kind of date, whether it is a
temporal attribute's write or a date filter's bound or value. The error's `source` says which
value it was, so the message names none:

| Kind | Default `detail` |
| --- | --- |
| `date_time` | `This value is not an RFC 3339 date-time with an offset, such as {example}.` |
| `date` | `This value is not a date like {example}.` |
| `time` | `This value is not a time like {example}.` |
| `formatted_date_time` | `This value is not a date-time like {example}.`, for a `DateTime` whose format no RFC 3339 keyword names |

`{example}` is the field's or filter's declared `->example()`, else `2026-10-01T00:00:00Z`,
`2026-10-01` or `09:42:00Z`. A field in a format of its own shows 25 October 2026 at 14:30 UTC
in that format, as its schema description does.

These errors keep their codes, `ATTRIBUTE_VALUE_INVALID` and `FILTER_VALUE_INVALID`, and carry
a more specific key below the code as the error's `detailVariant`, such as
`ATTRIBUTE_VALUE_INVALID.date_time` or `FILTER_VALUE_INVALID.date`. A resolver that also
implements `ErrorDetailVariantResolverInterface` is asked for that key first, then for the
code's own `detail()`, so a resolver written against `ErrorMessageResolverInterface` alone keeps
working and its code-level detail still applies:

```php
use haddowg\JsonApi\Schema\Error\ErrorDetailVariantResolverInterface;

$server = Server::make()->withErrorMessageResolver(
    new class implements ErrorDetailVariantResolverInterface {
        public function title(string $code): ?string
        {
            return null;
        }

        public function detail(string $code): ?string
        {
            return null;
        }

        public function detailVariant(string $variant): ?string
        {
            return [
                'ATTRIBUTE_VALUE_INVALID.date' => 'Ce n\'est pas une date comme {example}.',
                'FILTER_VALUE_INVALID.date' => 'Ce n\'est pas une date comme {example}.',
            ][$variant] ?? null;
        }
    },
);
```

An adapter's own validation error for a date attribute, such as a `422` under
`VALIDATION_FAILED`, carries the `ATTRIBUTE_VALUE_INVALID` keys too, so one translation covers
both.

## Unexpected throwables: the generic 500

The error handler catches *any* `\Throwable`, not just `JsonApiExceptionInterface`.
A non-JSON:API throwable (a bug, a database failure, a third-party error) becomes a
generic `500 Internal Server Error` document, so the client always receives valid
JSON:API. What that 500 contains depends on the `$debug` flag passed to
[`ErrorHandlerMiddleware`](middleware.md):

- **`$debug = false` (default, production)** — a redacted error: `status: "500"`,
  `title: "Internal Server Error"`, nothing else. The original message, file, and
  trace never leak.
- **`$debug = true` (development)** — the throwable's message becomes the error
  `detail`, its non-zero code becomes the error `code`, and the diagnostics go into
  the **error object's** `meta`:

  ```json
  {
      "errors": [
          {
              "status": "500",
              "title": "Internal Server Error",
              "detail": "Undefined method ...",
              "meta": {
                  "exception": "RuntimeException",
                  "file": "/app/src/...",
                  "line": 42,
                  "trace": [ ... ]
              }
          }
      ]
  }
  ```

The diagnostics live in `meta` because that is the spec-faithful home: an error
object's `source` locates request parts and there is no standard member for a
stack trace. The trace has its call **arguments stripped** from every frame (so no
request value or secret rides along in the trace), mirroring
`laravel-json-api/exceptions`.

The mapping itself is a public, stateless seam,
`Schema\Error\InternalServerError::for(\Throwable $throwable, bool $debug = false): Error`,
so a framework integration that owns its own error handling produces the exact same
generic-500 error object without re-implementing it. The seam is pure: it returns
the single `Error` value object and does **not** log, derive an HTTP status, or
build a response — the caller wraps it (`ErrorResponse::fromErrors(...)`) and logs
as it sees fit.

If you pass a PSR-3 `LoggerInterface` to the error handler, every unexpected
throwable is also logged at `error` level — **regardless of the debug flag** — with
the throwable under the `exception` log context. Typed `JsonApiExceptionInterface`
throwables are *not* logged: they are expected, client-facing outcomes.

> Leave `$debug` off in production. The trace, message, and file path can disclose
> internals.

## The contract

Every typed exception implements `Exception\JsonApiExceptionInterface`, which
extends `\Throwable` and adds two methods:

```php
interface JsonApiExceptionInterface extends \Throwable
{
    /** @return list<Error> the JSON:API error objects describing what went wrong */
    public function getErrors(): array;

    /** The HTTP status code the response should carry. */
    public function getStatusCode(): int;
}
```

The exception exposes the error **data** and the status — it never builds a
document; assembling the document is the serialization layer's job. There is no
factory to inject and no indirection: you throw the exception directly and the
library catches it.

`Exception\AbstractJsonApiException` is the base for every concrete class. It
extends `\Exception`, takes `(string $message, int $statusCode)`, forwards both to
`parent::__construct()` (so `getCode()` mirrors the status), and implements
`getStatusCode()`; each subclass implements `getErrors()`. You only touch this base
when you write your own exception.

### Describing an error code

`getErrors()` builds its error objects at throw time from constructor state, so nothing
can read the catalogue off a class without inventing arguments for it. A second,
**optional** contract closes that gap:

```php
interface DescribedErrorInterface extends JsonApiExceptionInterface
{
    /** The invariant description of this exception's error code. */
    public static function describe(): ErrorDescriptor;
}
```

An `ErrorDescriptor` carries the parts that are the same for every occurrence: the `code`,
the `status`, the default `title`, the names and types of the `context` placeholders, the
`source` member the exception always fills, the `ErrorFeature` (if any) the error depends
on, and three optional members written for whoever reads the generated document:
`description`, `exampleDetail` and `exampleSource`. Every exception core ships implements it **and** renders
its errors through `ErrorDescriptor::toError()`, so the description and the rendered error
cannot disagree.

That is what lets the [OpenAPI projection](openapi.md#the-error-code-catalogue) catalogue
every code without ever constructing an exception. Describing your
own exception is opt-in and costs nothing if you skip it.

### Telling API consumers what a code means

`title` names the error. It does not tell a client developer what to do when it arrives.
That goes in `description`: one or two sentences on what happened and what the client
should do differently. When the `detail` a client receives names something from its own
request, an `exampleDetail` shows what one looks like.

```php
use haddowg\JsonApi\Exception\AbstractJsonApiException;
use haddowg\JsonApi\Exception\DescribedErrorInterface;
use haddowg\JsonApi\Exception\ErrorDescriptor;

final class PasswordExpired extends AbstractJsonApiException implements DescribedErrorInterface
{
    public function __construct()
    {
        parent::__construct('Your password has expired.', self::describe()->status);
    }

    public static function describe(): ErrorDescriptor
    {
        return new ErrorDescriptor(
            code: 'PASSWORD_EXPIRED',
            status: 401,
            title: 'Password expired',
            description: 'The account\'s password has passed its expiry date. Change the password, then sign in again.',
        );
    }

    public function getErrors(): array
    {
        return [self::describe()->toError(detail: $this->getMessage())];
    }
}
```

The projection writes the description onto the code's branch of its shape (`Error401`
here) and the example detail into the code's entry of the `401` response's examples.
Neither reaches an error object, so keep the guidance out of the default `detail`: a
[message resolver](#localizing-and-overriding-error-copy) may replace that per locale, and a
generated client never sees it. Both arguments are optional.

A descriptor that declares a `source` should also give `exampleSource`, one value of that
member: `/data/attributes/title` for a pointer, `include` for a parameter, `Accept` for a
header. Each shared error response in the document carries an
[example](openapi.md#operation-examples) per code, and your code's needs a value for the
`source` it always fills. Without one, your code gets no example and the projector reports
the gap. Every code core ships declares one, and an `exampleDetail` too, so each error
example shows the `detail` a client reads.

### Declaring what an error puts in `meta`

An error that puts data in `meta` declares those members on its descriptor, with the same
field builders a resource's attributes use. The projection publishes them as a closed `meta`
object on the code's shape, so a generated client can type `meta` instead of handing back an
untyped map:

```php
use haddowg\JsonApi\Resource\Field\ArrayList;
use haddowg\JsonApi\Resource\Field\Str;

new ErrorDescriptor(
    code: 'INSUFFICIENT_SCOPE',
    status: 403,
    title: 'Insufficient scope',
    meta: [
        ArrayList::make('requiredScopes')->of('string')->required()
            ->describedAs('Every scope the request needs.')
            ->example(['articles:read', 'articles:write']),
        ArrayList::make('missingScopes')->of('string')->required()
            ->describedAs('The required scopes the access token does not grant.')
            ->example(['articles:write']),
        Str::make('include')->describedAs('The `include` path whose hop needs the missing scopes.'),
    ],
);
```

- A member declared `required()` is in every error object of the code, so the shape
  requires `meta`. A code whose members are all optional leaves `meta` optional.
- The declaration is closed: the shape admits no member it does not name, so declare every
  member `getErrors()` can put in `meta`.
- Each member's `example()` feeds the code's example. A required member without one drops
  the code's example and the projector reports the gap; an optional one is simply left out.
- Codes at one status that fill the same `source` and declare the same `meta` share a
  shape. A code with its own `meta` gets a shape of its own, named after it.

Core declares `meta` for `INSUFFICIENT_SCOPE` and for the two invalid-JSON body errors,
whose optional `original` holds the body that failed to parse.

### Contributing your codes to the catalogue

`ErrorCatalog` is assembled from sources, each of which yields described-error classes:

```php
interface ErrorCatalogSourceInterface
{
    /** @return iterable<class-string<DescribedErrorInterface>> */
    public function describedErrors(): iterable;
}
```

Core's own codes come from `CoreErrorSource`, which reads the classes filed under
`src/Exception` at projection time. `ErrorCatalog::core()` is that source on its own —
the catalogue as core ships it.

Your codes join by adding a source. `ClassListErrorSource` takes the classes you name,
and anything else you write implements the one method:

```php
use haddowg\JsonApi\Exception\ClassListErrorSource;
use haddowg\JsonApi\Exception\CoreErrorSource;
use haddowg\JsonApi\Exception\ErrorCatalog;

$catalog = new ErrorCatalog(
    new CoreErrorSource(),
    new ClassListErrorSource(PaymentRequired::class, SubscriptionExpired::class),
);
```

The catalogue merges sources in order and drops a class two of them both name. Two
*different* classes claiming the same `code` is refused with a `\LogicException` naming
both: a code is the identifier a client dispatches on, so quietly letting one win would
publish one class's status and title under the other's code.

A source reaches a generated document through the server's OpenAPI metadata. Implement
`OpenApi\Metadata\ContributesErrorCodes` — `ServerMetadataInterface` plus an
`errorSources(): iterable` — and the projector puts those sources behind core's when it
builds that server's catalogue. Contribution is per server, so your codes appear only in
the documents of servers that offer them. The [Symfony](https://github.com/haddowg/json-api-symfony)
and [Laravel](https://github.com/haddowg/json-api-laravel) integrations wire this from
their own discovery.

`ErrorFeature` gates core's codes on core's capabilities and is a closed enum; a
contributed descriptor leaves `feature` at `null` and is published on every server that
registers it.


### Scoping a code to the operations that raise it

A code is offered by every operation's error response for its status unless its descriptor
says otherwise. Core's own codes are each offered only on the operations whose runtime can
raise them, such as `CLIENT_GENERATED_ID_NOT_SUPPORTED` on the creates of a type that refuses
a client id, or the `sort` codes on the operations that read `sort`
([the full list](openapi.md#the-error-code-catalogue)). Core reads what decides a code from
your field and relation definitions, such as a `readOnly(when:)` predicate, and an adapter
declares what only it knows, such as which operations its security layer can refuse; a code
nothing rules out is offered. When only some operations
raise one of your own codes, give its descriptor a `scope`:
`ErrorScope::on('articles', 'update', 'delete')` for operations of one type,
`ErrorScope::kinds(OperationKind::Delete)` for every delete. The
[projection](openapi.md#scoping-a-code-to-the-operations-that-raise-it) then offers the code
only there, and on the Atomic Operations endpoint when the scope covers a write a batch can
perform. To scope an error you do not own, catalogue it through a `ScopedErrorSource`,
whose scope replaces the descriptor's.
## Writing your own exception

Domain-specific failures fit the same model. Extend `AbstractJsonApiException`,
pass your message and status up, and return your error data. The example app's
[`PaymentRequired`](../examples/music-catalog/src/Exception/PaymentRequired.php) is
the worked witness — an HTTP `402` the catalogue itself never defines:

```php
use haddowg\JsonApi\Exception\AbstractJsonApiException;
use haddowg\JsonApi\Schema\Error\Error;

final class PaymentRequired extends AbstractJsonApiException
{
    public function __construct(string $detail = 'This operation requires an active premium subscription.')
    {
        parent::__construct($detail, 402);
    }

    public function getErrors(): array
    {
        return [
            new Error(
                status: '402',
                code: 'PAYMENT_REQUIRED',
                title: 'Payment required',
                detail: $this->getMessage(),
            ),
        ];
    }
}
```

The handler `throw`s it when a write demands a capability the caller lacks —
creating a private playlist without the `premium` flag, in `guardPremium()`. It
then flows through the *same* [`ErrorHandlerMiddleware`](middleware.md) as the
built-in catalogue and renders a spec-compliant `402` with no special-casing.
Reference global classes like `\Exception` with a leading backslash inline, matching
the codebase style.

Add `implements DescribedErrorInterface` and a static `describe()` to have the code join
the projected catalogue, then point a [source](#contributing-your-codes-to-the-catalogue)
at it — see [the worked example](openapi.md#the-error-code-catalogue). Without that the
exception still works exactly as above; it simply reaches a generated client as a plain
`code` string.

## The exception catalogue

Every concrete exception lives under the `haddowg\JsonApi\Exception` namespace. The
**status** is the HTTP status the response carries; the **code** is the JSON:API
error object's `code` member; the **source** column names the error object's
`source` kind (a `pointer` into the body, a query `parameter`, or none).

The tables say when core throws each one. What a client developer reads instead is the
code's `description`, written for someone calling your API rather than building it, and
published on the code's [schema component](openapi.md#the-error-code-catalogue). Read it
off the descriptor with `FilterParamUnrecognized::describe()->description`.

### Request body & document structure

| Exception | Status | Error code | Source | Thrown when |
|---|---|---|---|---|
| `DataMemberMissing` | 400 | `DATA_MEMBER_MISSING` | pointer | The top-level `data` member is absent where required. |
| `ResourceTypeMissing` | 400 | `RESOURCE_TYPE_MISSING` | pointer | A resource object has no `type`. |
| `ResourceIdMissing` | 400 | `RESOURCE_ID_MISSING` | pointer | An update's resource object has no `id`, a singleton's included. |
| `ResourceIdInvalid` | 400 | `RESOURCE_ID_INVALID` | pointer | The `id` member is present but not a string. |
| `RequestBodyInvalidJson` | 400 | `REQUEST_BODY_INVALID_JSON` | — | The request body is not well-formed JSON. |
| `RequestBodyInvalidJsonApi` | 400 | `REQUEST_BODY_INVALID_JSON_API` | pointer | The body fails JSON:API [schema validation](schema-validation.md). |
| `RequiredTopLevelMembersMissing` | 400 | `REQUIRED_TOP_LEVEL_MEMBERS_MISSING` | — | The document has none of `data`, `errors`, `meta`. |
| `TopLevelMemberNotAllowed` | 400 | `TOP_LEVEL_MEMBER_NOT_ALLOWED` | — | `included` is present without a top-level `data`. |
| `TopLevelMembersIncompatible` | 400 | `TOP_LEVEL_MEMBERS_INCOMPATIBLE` | — | `data` and `errors` coexist in one document. |
| `AttributeValueInvalid` | 422 | `ATTRIBUTE_VALUE_INVALID` | pointer (`/data/attributes/<name>`) | An attribute's value cannot be cast by its field, such as an unparseable date-time. |

### Resource identifiers

| Exception | Status | Error code | Source | Thrown when |
|---|---|---|---|---|
| `ResourceIdentifierTypeMissing` | 400 | `RESOURCE_IDENTIFIER_TYPE_MISSING` | — | A resource identifier has no `type`. |
| `ResourceIdentifierTypeInvalid` | 400 | `RESOURCE_IDENTIFIER_TYPE_INVALID` | — | A resource identifier's `type` is not a string. |
| `ResourceIdentifierIdMissing` | 400 | `RESOURCE_IDENTIFIER_ID_MISSING` | — | A resource identifier carries neither `id` nor `lid`. |
| `ResourceIdentifierIdInvalid` | 400 | `RESOURCE_IDENTIFIER_ID_INVALID` | — | A resource identifier's `id` is not a string. |
| `ResourceIdentifierLidInvalid` | 400 | `RESOURCE_IDENTIFIER_LID_INVALID` | — | A resource identifier's `lid` is not a string. |
| `ResourceIdConflict` | 409 | `RESOURCE_ID_CONFLICT` | pointer (`/data/id`) | An update body's `id` is not the `id` in the URL. |
| `LocalIdNotSupported` | 400 | `LOCAL_ID_NOT_SUPPORTED` | pointer | A request outside an [Atomic Operations](atomic-operations.md) batch carries a `lid`. |

### Client-generated ids

| Exception | Status | Error code | Source | Thrown when |
|---|---|---|---|---|
| `ClientGeneratedIdNotSupported` | 403 | `CLIENT_GENERATED_ID_NOT_SUPPORTED` | pointer | The client supplied an `id` but the type does not accept client-generated ids. |
| `ClientGeneratedIdRequired` | 403 | `CLIENT_GENERATED_ID_REQUIRED` | pointer | The type requires a client-generated `id` and none was supplied. |
| `ClientGeneratedIdAlreadyExists` | 409 | `CLIENT_GENERATED_ID_ALREADY_EXISTS` | pointer | The supplied client-generated `id` is already in use. |
| `ResourceIdUndecodable` | 422 | `RESOURCE_ID_UNDECODABLE` | pointer (`/data/id`) | A client-generated `id` is well-formed but the type's [id encoder](ids.md#encoding-when-the-wire-id-differs-from-the-storage-key) cannot decode it. |

### Relationships

| Exception | Status | Error code | Source | Thrown when |
|---|---|---|---|---|
| `RelationshipNotExists` | 404 | `RELATIONSHIP_NOT_EXISTS` | — | The requested relationship does not exist on the resource (or its endpoint is suppressed). |
| `RelationshipTypeInappropriate` | 400 | `RELATIONSHIP_TYPE_INAPPROPRIATE` | pointer | A relationship's linkage has the wrong cardinality (e.g. a `POST`/`DELETE` against a to-one). |
| `FullReplacementProhibited` | 403 | `FULL_REPLACEMENT_PROHIBITED` | pointer | A full replacement of a relationship that forbids it is attempted. |
| `AdditionProhibited` | 403 | `ADDITION_PROHIBITED` | pointer | An addition to a relationship that forbids it is attempted. |
| `RemovalProhibited` | 403 | `REMOVAL_PROHIBITED` | pointer | A removal from a relationship that forbids it is attempted. |
| `MembershipChangeProhibited` | 403 | `MEMBERSHIP_CHANGE_PROHIBITED` | pointer | A replacement of a to-many whose members are fixed lists a different set of members. |
| `AttributeWriteProhibited` | 403 | `ATTRIBUTE_WRITE_PROHIBITED` | pointer (`/data/attributes/<name>`) | A write body sends a read-only or computed attribute on a server that [rejects them](server.md#rejecting-read-only-attributes); one error per attribute. |
| `RelatedAttributeOwnerMissing` | 422 | `RELATED_ATTRIBUTE_OWNER_MISSING` | pointer (`/data/attributes/<name>`) | A write targets an attribute flattened `on()` a to-one relation whose related model is absent (require-exists — no auto-instantiate). |
| `ResourceTypeUnacceptable` | 409 | `RESOURCE_TYPE_UNACCEPTABLE` | pointer | A resource `type` is not a string or is rejected by the hydrator. |

### Query parameters

| Exception | Status | Error code | Source | Thrown when |
|---|---|---|---|---|
| `QueryParamMalformed` | 400 | `QUERY_PARAM_MALFORMED` | parameter | A query parameter's value is malformed. |
| `QueryParamUnrecognized` | 400 | `QUERY_PARAM_UNRECOGNIZED` | parameter | A query parameter is not recognized. |
| `FilterParamUnrecognized` | 400 | `FILTERING_UNRECOGNIZED` | parameter | A `filter[...]` key is not recognized for the type. |
| `InclusionUnsupported` | 400 | `INCLUSION_UNSUPPORTED` | parameter | The endpoint does not support `include`. |
| `InclusionUnrecognized` | 400 | `INCLUSION_UNRECOGNIZED` | parameter | An `include` path is not recognized for the type. |
| `InclusionNotAllowed` | 400 | `INCLUSION_NOT_ALLOWED` | parameter | An `include` path names a relation marked `cannotBeIncluded()`, is outside the root's `getAllowedIncludePaths()` whitelist, or is at or below one of its `getExcludedIncludePaths()`. |
| `InclusionDepthExceeded` | 400 | `INCLUSION_DEPTH_EXCEEDED` | parameter | An `include` path is deeper than the effective maximum include depth. |
| `SortingUnsupported` | 400 | `SORTING_UNSUPPORTED` | parameter | The endpoint does not support `sort`. |
| `SortParamUnrecognized` | 400 | `SORTING_UNRECOGNIZED` | parameter | A `sort` field is not recognized, including a key a [sort family](sorts.md#sort-families-keys-matched-by-prefix) declines or the bare prefix of a family. |
| `FieldsetMemberUnrecognized` | 400 | `FIELDSET_MEMBER_UNRECOGNIZED` | parameter | A `fields[TYPE]` member names no field of that type, or a key of an attribute it can't [select](sparse-fieldsets-and-includes.md#nested-fieldsets), under [strict query-parameter validation](content-negotiation.md#strict-query-parameter-validation-on-by-default). |
| `FilterValueInvalid` | 400 | `FILTER_VALUE_INVALID` | parameter | A `filter[...]` value fails the [value constraints](filters.md#validating-filter-values) its filter declares; one error per failed constraint. |
| `PaginationKindUnknown` | 400 | `PAGINATION_KIND_UNKNOWN` | parameter (`page[kind]`) | `page[kind]` names a strategy the type's [pagination menu](pagination.md#offering-a-menu-of-strategies) does not offer. |
| `PagePartitionUnrecognized` | 400 | `PAGE_PARTITION_UNRECOGNIZED` | parameter (`page[partition]`) | `page[partition]` names a key the collection does not [partition its pages](pagination.md#partitioned-pages) by. A collection that partitions by no key ignores `page[partition]`. |
| `PagePartitionFilterMissing` | 400 | `PAGE_PARTITION_FILTER_MISSING` | parameter (`filter[<key>]`) | A partitioned page sent no value for the filter its `page[partition]` names. |
| `PagePartitionLimitExceeded` | 400 | `PAGE_PARTITION_LIMIT_EXCEEDED` | parameter (`filter[<key>]`) | A partitioned page asked for more partitions than the server's cap, 50 unless `Server::withMaxPagePartitions()` sets another. |
| `PagePartitionCursorUnsupported` | 400 | `PAGE_PARTITION_CURSOR_UNSUPPORTED` | parameter (`page[after]` or `page[before]`) | A cursor was sent beside `page[partition]`; a partitioned page by cursor is the first page only. |
| `CursorMalformed` | 400 | `CURSOR_MALFORMED` | parameter | A `page[after]`/`page[before]` cursor cannot be decoded. |
| `CursorStale` | 400 | `CURSOR_STALE` | parameter | A cursor was issued for a different `sort` than the request asks for. Thrown by the data provider, which owns the sort-to-keyset mapping. |
| `RelationshipCountNotAllowed` | 400 | `RELATIONSHIP_COUNT_NOT_ALLOWED` | parameter | `withCount` names a relationship that is not a [countable](profiles/countable.md) to-many. |

> Two codes deliberately differ from their class name:
> `FilterParamUnrecognized` carries `FILTERING_UNRECOGNIZED` and
> `SortParamUnrecognized` carries `SORTING_UNRECOGNIZED`. Match the **code** string
> exactly when you assert on it — do not derive it from the class name.

### Content negotiation

| Exception | Status | Error code | Source | Thrown when |
|---|---|---|---|---|
| `MediaTypeUnsupported` | 415 | `MEDIA_TYPE_UNSUPPORTED` | header | The request `Content-Type` media type is not supported. |
| `MediaTypeUnacceptable` | 406 | `MEDIA_TYPE_UNACCEPTABLE` | header | No `Accept` media type can be satisfied. |

The `415` / `406` asymmetry is intentional — see
[content negotiation](content-negotiation.md) for why an unsupported
`Content-Type` and an unsatisfiable `Accept` get different statuses.

### Atomic Operations

| Exception | Status | Error code | Source | Thrown when |
|---|---|---|---|---|
| `AtomicOperationsInvalid` | 400 | `ATOMIC_OPERATIONS_INVALID` | pointer (`/atomic:operations…`) | The [Atomic Operations](atomic-operations.md) document or one of its operations is structurally malformed. |
| `LocalIdConflict` | 400 | `LOCAL_ID_CONFLICT` | pointer (the failing operation) | Two operations in one batch create a resource of the same type under the same `lid`. |
| `LocalIdNotFound` | 400 | `LOCAL_ID_NOT_FOUND` | pointer (the failing operation) | An operation refers to a `lid` no earlier operation in the batch created. |

### Authentication & authorization

| Exception | Status | Error code | Source | Thrown when |
|---|---|---|---|---|
| `AuthenticationRequired` | 401 | `AUTHENTICATION_REQUIRED` | — | The request carried no credentials, or ones the server rejected. |
| `AccessDenied` | 403 | `ACCESS_DENIED` | — | An authenticated caller is not allowed to do what the request asks. |
| `InsufficientScope` | 403 | `INSUFFICIENT_SCOPE` | parameter or pointer | The access token does not grant every [OAuth scope](scopes.md) the request needs. |

Core never throws the first two. Authentication and authorization belong to your framework,
so the adapter translates its security layer's exceptions into them: the Symfony bundle
for a firewall `AuthenticationException` or an `AccessDeniedException`, the Laravel
package for an `AuthenticationException` or an `AuthorizationException`. Both take an
optional `detail` and the framework exception as `$previous`:

```php
throw new AccessDenied($debug ? $e->getMessage() : '', $e);
```

The `detail` is left out of the error object when it is empty. Pass the framework's
message only when it is safe to show, because it can name the rule that refused the
request.

This is also the path to take from your own firewall listener, voter or auth
middleware: throw `AuthenticationRequired` or `AccessDenied`, or let the framework's
security exception propagate, and the adapter renders it on JSON:API routes. Building
the error body yourself with [`ErrorRenderer`](#rendering-errors-outside-the-request-lifecycle)
is for code that runs outside those routes.

### Routing

| Exception | Status | Error code | Source | Thrown when |
|---|---|---|---|---|
| `MethodNotAllowed` | 405 | `METHOD_NOT_ALLOWED` | — | The path exists but takes no request with this method, such as a `PATCH` to a read-only type. |

Core routes nothing, so core never throws it either. An adapter whose router finds the path
but no route for the method renders it, passing the method and the methods the path does
accept. The response carries those in the `Allow` header, which HTTP requires of a `405`:

```php
throw new MethodNotAllowed($request->getMethod(), ['GET'], $routerException);
```

The code is catalogued only for a server whose OpenAPI metadata implements
`OpenApi\Metadata\DeclaresMethodNotAllowed` and returns `true` from
`rendersMethodNotAllowed()`. The Symfony bundle and the Laravel package both do. A server
that leaves these requests to its framework's own error page publishes the same document
it did before.

### Remote types

| Exception | Status | Error code | Source | Thrown when |
|---|---|---|---|---|
| `RemoteUnavailable` | 502 | `REMOTE_UNAVAILABLE` | parameter (`include`), when an include needed the read | The server owning a [remote type](federation.md) the response needs didn't answer, or answered with a server error. |
| `RemoteContractMismatch` | 502 | `REMOTE_CONTRACT_MISMATCH` | parameter (`include`), when an include needed the read | That server refused the read with a client error other than `401`, so its descriptor no longer matches it. |

Core doesn't send remote reads, so it never throws them itself; `RemoteDocument::orFail()`
does, for the adapter's remote provider. An owner's `401` becomes `AuthenticationRequired`
instead. Both carry the include path in `meta.include`, and keep the owner's name and
answer on the exception for your logs rather than in the error document. The codes are
catalogued only for a server whose metadata lists remote types.

### Resource & lifecycle

| Exception | Status | Error code | Source | Thrown when |
|---|---|---|---|---|
| `ResourceNotFound` | 404 | `RESOURCE_NOT_FOUND` | — | The requested resource does not exist. |
| `NoResourceRegistered` | 500 | `NO_RESOURCE_REGISTERED` | — | A serializer/hydrator is requested for an unregistered type — a wiring fault. |
| `ApplicationError` | 500 | `APPLICATION_ERROR` | — | A generic application error (e.g. routing failed to attach a `Target`). |

### Response side (defensive, dev/CI)

| Exception | Status | Error code | Source | Thrown when |
|---|---|---|---|---|
| `ResponseBodyInvalidJson` | 500 | `RESPONSE_BODY_INVALID_JSON` | — | A rendered response body is not well-formed JSON. |
| `ResponseBodyInvalidJsonApi` | 500 | `RESPONSE_BODY_INVALID_JSON_API` | pointer | A rendered response fails JSON:API [schema validation](schema-validation.md). |

The two response-side exceptions surface only when the optional
[`ResponseValidationMiddleware`](middleware.md) is wired — a development/CI guard
that validates your *own* output against the spec.

> **5xx signals a server fault, not a client mistake.** `NoResourceRegistered`,
> `ApplicationError`, and the two response-side exceptions mean a configuration or
> internal problem — a type used without being registered on the
> [server](server.md), routing that did not attach a `Target`, output your code
> produced that does not validate. They still render as proper error documents so
> the client receives valid JSON:API, but they are *your* bug to fix, never the
> client's.

## What the error handler does *not* do

The error handler does **not** inspect a successful return value. A PSR-15 handler
can only return a PSR-7 response, and the [response value objects](responses.md) are
not `ResponseInterface`, so a returned `DataResponse`/`ErrorResponse`/etc. is
rendered by the operations adapter, not here. A successful PSR-7 response passes
through the error handler unchanged. The handler's one job is to catch what is
*thrown*.

## Next / See also

- [Middleware](middleware.md) — where `ErrorHandlerMiddleware` sits and why it must
  be outermost.
- [Responses](responses.md) — `ErrorResponse` and the success-side response value
  objects.
- [Concepts](concepts.md#errors) — the `Error` and `ErrorSource` value objects in
  the wider model.
- [Content negotiation](content-negotiation.md) — the `415`/`406` asymmetry in
  full.
- [Documentation index](index.md) — the full page list.
