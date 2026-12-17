# Classification Store Configuration

The configuration of a Classification Store (its collections, groups, sub groups and keys) can be queried without a
data object. The queries are part of the schema if the `Classification Store Configuration` generic type has its `read`
setting enabled for the endpoint (see [Schema Settings](../01_Configuration/02_Schema_Settings.md#classification-store-settings)).
It is disabled by default.

The value queries (`csGroup`, `csFeature*`) describe what is stored on one object; these queries describe what the store
offers. A key that belongs to no group, a group that is active on no object and a disabled key are all returned.

- `getClassificationstoreConfiguration(id: Int, identifier: String)` returns one store by its numeric id or by its
  identifier, `null` if there is none. Exactly one of the two arguments is required.
- `getClassificationstoreConfigurationListing` returns a connection of the stores the endpoint's published classes
  reach, in ascending id order.

A store is reached when a class in the endpoint's `queryEntities` exposes a `classificationstore` column whose field
uses it. The narrowing is at store level: a store in that set is published whole, with all of its collections, groups,
sub groups and keys, including those no published class uses. A store outside it resolves to `null` in
`getClassificationstoreConfiguration` (not an error), and with the setting on but no published classes the listing is
empty with a `totalCount` of 0.

A store offers the connections `collections`, `groups`, `subGroups` and `keys`; a collection offers `groups`, a group
offers `keys`.

## Paging

Every list of entities is a connection like `getTranslationListing`: `edges { cursor node }` and `totalCount`, with the
arguments `first` and `after`. `after` is the number of entries to skip. Without `first` a connection holds at most 100 edges, while `totalCount`
still counts every entry the connection serves. There is no upper bound on `first`: a larger value is honoured in full.
A `first` below 1 is refused with an error naming the argument.

Unlike the Simple REST configuration endpoint, which hands back the whole configuration in one response, a GraphQL
query can ask for a store, its groups and each group's keys at once, so a connection cannot be left unbounded by default.

`collection.groups` and `group.keys` are in ascending order of the relation's `sorter`, ties by id; the connections of a
store are in ascending id order. An edge of `group.keys` also carries `subGroup`, the identifier of the sub group of
that assignment, `null` where none is stored.

## Labels

Every entity, the store included, has `labels`: one entry per stored label row, in ascending language order, with its
`title` and `description`. This includes languages that are not valid languages of the installation. A language with no
stored row has no entry, `description` is `null` where the row has none, and an entity without rows has an empty list;
the name of the entity is not used as a replacement.

## Option Labels

A key has `optionLabels`: one entry `{option, language, label}` per stored option label row of that key, in ascending
order of `option`, then `language`. The rows are published as stored, without language fallback or resolution: a
language that is not a valid language of the installation, or an option the key's `definition` no longer lists, is
still published. An absent row has no entry, `label` is `null` where the row has none, and a key without rows has an
empty list. The list is the same on a key wherever it appears, in `store.keys` or in `group.keys`.

## Custom Metadata

If the `Classification Store Custom Metadata` setting is also enabled, collections, groups, sub groups and keys have a
`customMetadata` field with the stored pairs `{key, value}` of that entity (`value` is published as stored: a string, a
number, a list or an object, or null; a string is never parsed). The store has no such field.

## Identifiers and Keys

Stores, collections, groups, sub groups and keys have `identifier`, `null` if none is stored. A key has its `type` as
stored, also for the types the value queries do not publish (e.g. `structuredTable`, `password`), an `enabled` flag, its `definition` (the decoded value definition, the same object Simple REST publishes; empty where none is stored) and
`localized`: the stored flag, or `null` where the key has none and inherits the flag of the class field.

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
