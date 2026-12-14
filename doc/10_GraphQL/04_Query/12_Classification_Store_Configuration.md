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
arguments `first` and `after`. `after` is the number of entries to skip. Without `first` the whole list is returned.

## Labels

Every entity, the store included, has `labels`: one entry per language configured in the installation with the stored
`title` and `description`. Both are `null` where no label is stored for that language; the name of the entity is not
used as a replacement.

## Custom Metadata

If the `Classification Store Custom Metadata` setting is also enabled, collections, groups, sub groups and keys have a
`customMetadata` field with the stored pairs `{key, value}` of that entity (`value` is JSON encoded unless it is a
string). The store has no such field.

## Identifiers and Keys

Groups and keys have `identifier`, `null` if none is stored. A key has its `type` as stored, also for the types the
value queries do not publish (e.g. `structuredTable`, `password`), and an `enabled` flag.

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
