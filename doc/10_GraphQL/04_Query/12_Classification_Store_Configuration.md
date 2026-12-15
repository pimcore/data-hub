# Classification Store Configuration

The configuration of a Classification Store (its collections, groups, sub groups and keys) can be queried without a
data object. The queries are part of the schema if the `Classification Store Configuration` generic type has its `read`
setting enabled for the endpoint (see [Schema Settings](../01_Configuration/02_Schema_Settings.md#classification-store-settings)).
It is disabled by default.

The value queries (`csGroup`, `csFeature*`) describe what is stored on one object; these queries describe what the store
offers. A key that belongs to no group, a group that is active on no object and a disabled key are all returned.

- `getClassificationstoreConfiguration(id: Int!)` returns one store by its numeric id, `null` if there is none.
- `getClassificationstoreConfigurationListing` returns a connection of all stores.

A store offers the connections `collections`, `groups`, `subGroups` and `keys`; a collection offers `groups`, a group
offers `keys`.

## Paging

Every list of entities is a connection like `getTranslationListing`: `edges { cursor node }` and `totalCount`, with the
arguments `first` and `after`. `after` is the number of entries to skip.

Without `first` a connection returns at most 100 edges, never the whole list; `totalCount` still counts every entry. There
is no upper limit: a `first` above 100 is honoured. A `first` below 1 is refused with an error that names the argument.

## Order

The store listing and the `collections`, `groups`, `subGroups` and `keys` of a store are returned in ascending order of
`id`. The `groups` of a collection and the `keys` of a group are returned in ascending order of the `sorter` of the
assignment, entries with an equal sorter in ascending `id`. `first` and `after` page through that same order.

## Labels

Every entity, the store included, has `labels`: one entry per language configured in the installation with the stored
`title` and `description`. Both are `null` where no label is stored for that language; the name of the entity is not
used as a replacement.

These fields do not duplicate one another. `name` and `identifier` are the non-localized technical identity of the
entity; the top-level `description` is the entity's own language-independent column, not a copy of a label. `labels`
is the per-language overlay on top of them, carrying the `title` and the `description` stored for one language, and it
falls back to neither — as above, a missing label stays `null`. A key also stores a `title` column of its own; it
serves an internal purpose and is not published among these configuration fields.

## Custom Metadata

If the `Classification Store Custom Metadata` setting is also enabled, collections, groups, sub groups and keys have a
`customMetadata` field with the stored pairs `{key, value}` of that entity (`value` is JSON encoded unless it is a
string). The store has no such field.

## Identifiers and Keys

Stores, collections, groups, sub groups and keys have `identifier`, `null` if none is stored. A key has its `type` as
stored, also for the types the value queries do not publish (e.g. `structuredTable`, `password`), an `enabled` flag and
`localized`: `true` for a localized key, `false` for a language independent one and `null` if the key leaves the decision
to the flag of the class field.

The edges of `keys` under a group carry `subGroup` next to `cursor` and `node`: the sub group of that assignment of the key
to the group, `null` if it has none. The same key can report a different sub group in each group it belongs to.

##### Sample Request
```graphql
{
  getClassificationstoreConfiguration(id: 1) {
    name
    labels { language title description }
    groups(first: 10) {
      totalCount
      edges {
        cursor
        node {
          identifier
          name
          keys { edges { node { name type enabled customMetadata { key value } } } }
        }
      }
    }
  }
}
```
