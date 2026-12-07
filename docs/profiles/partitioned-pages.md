# "Partitioned Pages" Profile

## Introduction

This is the specification of a
[profile](https://jsonapi.org/format/1.1/#profiles) for the JSON:API
specification. The URL for this profile is
`https://haddowg.github.io/json-api/profiles/partitioned-pages/`.

A client showing the first few contacts of each of several campaigns has to send one
paginated request per campaign. A filter on all the campaigns at once returns one page
across them, which may hold every contact of one campaign and none of another.

This profile lets a collection read return the first page of each value of one list filter
in a single response, and says where the client finds which resources belong to which value:

```http
GET /contacts?filter[campaign]=1,3,2&page[partition]=campaign&page[size]=10
Accept: application/vnd.api+json
```

returns up to ten contacts of each of campaigns 1, 3 and 2, each contact once in `data`, and
the members of each campaign in `meta.partitions`.

## Conventions

The key words "MUST", "MUST NOT", "REQUIRED", "SHALL", "SHALL NOT", "SHOULD",
"SHOULD NOT", "RECOMMENDED", "NOT RECOMMENDED", "MAY", and "OPTIONAL" in this
document are to be interpreted as described in BCP 14 [RFC2119] [RFC8174] when,
and only when, they appear in all capitals, as shown here. This is the same
interpretation the JSON:API specification applies to these key words; see its
[conventions](https://jsonapi.org/format/#conventions).

## Specification

### Concepts

#### Partition key

A **partition key** is the name of a filter whose value is a list, such as `campaign` in
`filter[campaign]=1,3,2`, that the server lets a client partition a collection's pages by.
The server decides which collections accept which partition keys.

#### Partition

A **partition** is one value of the partition key's filter together with the page of the
collection the server returns for it: the resources the collection holds when its filter is
narrowed to that one value, under every other filter and the sort of the request, cut the way
the server paginates the collection.

#### Partitioned page

A **partitioned page** is a response holding one partition for each distinct value of the
partition key's filter in the request.

### Query Parameters

`page[...]` members are the server's to define, so this profile reserves no query
parameter. A server implementing it names the partition key in a `page` member; this
document uses `page[partition]`:

```
page[partition] = <partition key>
```

The request **MUST** also send the partition key's filter with at least one value. Every other
`page` member keeps the meaning the server gives it, and applies to each partition alone: with
page-number pagination, `page[number]=2` is the second page of every partition.

### Processing

#### Profile negotiation

A client does **not** have to ask for this profile. A server that implements it **MUST**
process `page[partition]` whether or not the request negotiated the profile, so a request
carrying only `Accept: application/vnd.api+json` may use it.

#### Building the partitions

For each distinct value of the partition key's filter, in the order the request lists them,
the server **MUST** build that value's partition as described above. The request's sort
**MUST** apply within each partition, and so **MUST** the order the server uses when the
request sends no sort.

A partition with no resources is still a partition: the server **MUST NOT** leave out a
value the request named.

A server **MAY** limit how many values one request partitions by.

A server whose pagination marks a position with a cursor **MUST** return the first page of
each partition only, since a cursor marks a resource's position within one partition. Each
partition's further pages are the collection read with the filter narrowed to that partition's
value.

#### Advertising an applied profile

When a server returns a partitioned page, it **MUST** advertise the profile on the response
as the base specification requires: the profile URI **MUST** be present in the `profile`
parameter of the response `Content-Type` media type and in the document's top-level
`jsonapi.profile`. When the request does not partition its page, the server **MUST NOT** add
the profile to a response the client did not negotiate it for.

### Document Structure

#### Primary data

A resource may belong to several partitions, and a document holds one resource object per
`type` and `id`. The primary `data` **MUST** be an array holding every resource of every
partition, each exactly once, in the order the resources first appear when the partitions are
read in request order.

#### `meta.partitions`

The top-level `meta` **MUST** contain a `partitions` member: an object with one member per
value the request named, named by the value. Each member is an object with:

- `ids` (**REQUIRED**): an array of the `id`s of the partition's resources, in the
  partition's order. Every `id` names a resource in the primary `data` of the partition's
  collection's type. An empty partition has an empty array.
- `page` (**REQUIRED**): an object holding the pagination meta the server renders in
  `meta.page` for an ordinary page of the collection, for this partition's page: its page
  number or offset, its size, and its total when the server counts.

```json
"meta": {
  "partitions": {
    "1": { "ids": ["c9", "c4"], "page": { "currentPage": 1, "perPage": 10, "total": 42 } },
    "3": { "ids": ["c4"], "page": { "currentPage": 1, "perPage": 10, "total": 1 } },
    "2": { "ids": [], "page": { "currentPage": 1, "perPage": 10, "total": 0 } }
  }
}
```

The top-level `meta` **MUST NOT** carry a `page` member for the response as a whole.

#### Links

The top-level `links` **MUST** carry `self` and **MUST NOT** carry the pagination links
`first`, `prev`, `next` or `last`. Each partition's further pages are the collection read
with the filter narrowed to that partition's value, which carries its own pagination links.

### Error Cases

A server **MUST** respond `400 Bad Request` with an
[error object](https://jsonapi.org/format/1.1/#error-objects) whose `source.parameter` names
the parameter at fault when:

- `page[partition]` names a key the collection does not accept as a partition key
  (`source.parameter` is `page[partition]`);
- the request sends no value for the partition key's filter (`source.parameter` is
  `filter[<key>]`);
- the request names more values than the server's limit (`source.parameter` is
  `filter[<key>]`);
- the server paginates the collection by cursor and the request carries a cursor
  (`source.parameter` names the cursor parameter).

## Notes

- A server describing its API in OpenAPI can document the partition keys on the `page`
  parameter and the `meta.partitions` document beside the collection document, as
  [this library's projection](../openapi.md#pagination-strategy-x-paginator) does.
