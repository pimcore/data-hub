# Schema Settings

Schema settings define which data entities (Data Object classes, Assets, Documents) should be exposed via the endpoint. For Assets and Documents, default schemas are provided, for Data Object classes the schema can be defined in the field configuration.

<div class="image-as-lightbox"></div>

![Add](../../img/graphql/schema_add.png)

## Query Schema

Here you can configure which Data Objects Classes can be exposed. 

### Available Fields Configuration

When adding a new entity with the `Add` button, you can access the `Available Fields Configuration` window with a right-click on the `Settings` icon. You can then define all the target Data Object Class fields you want to make available.

In addition, you can employ a set of operators.

<div class="image-as-lightbox"></div>

![Schema Settings](../../img/graphql/schema.png)

:::info

Please note that not all data types are supported yet!

:::

You will get a notice if you try to add an unsupported data type.

#### System Columns

Every Data Object type of the endpoint contains `id`, `creationDate`, `modificationDate`, `classname` and `index`,
whether they are selected or not; the query field configuration shows them as "always included". The type also always
contains `version`, `objectType`, `childrenSortBy`, `tags`, `properties`, `parent`, `children` and `_siblings`; these
are not listed in the field configuration.

`fullpath`, `key` and `published` are only part of the type if they are selected. In the query schema,
`Insert all definitions` adds them together with the class fields.

## Mutation Schema

Here you can decide if Data Objects for the selected class can be created, updated or deleted from the endpoint.
The generated `update<Class>` and `delete<Class>` mutations only act on Data Objects (and variants) of that class;
objects of other classes and folders are treated as unknown. Asset and document folders can only be deleted
with the folder mutations (`deleteAssetFolder`, `deleteDocumentFolder`), and the folder mutations
only act on folders.

:::caution

Be aware that a Data Object deleted from an endpoint will be definitively deleted of Pimcore.

:::

### Available Fields Configuration

As for the `Query Schema` field, you can select the fields you want to expose and/or make available for changes in the `Available Fields Configuration` you can open by clicking on the `Settings` icon.
 
## Generic Types

Here you can define which data types can be created, read, updated or deleted from an endpoint.

### Classification Store Settings

Two generic types only have a `read` right; both are off for an endpoint that has never set them.

- `Classification Store Configuration` adds the `getClassificationstoreConfiguration` and
  `getClassificationstoreConfigurationListing` queries and the labels of the configuration entities.
- `Classification Store Custom Metadata` adds the `customMetadata` field to the collection, group, sub group and key
  types of that query. It publishes nothing on its own: granting it without `Classification Store Configuration`
  leaves the schema unchanged, because the configuration query is what carries the custom metadata.

See [Classification Store Configuration](../04_Query/12_Classification_Store_Configuration.md).

### Folder Read Settings

The `read` setting of the `Object Folder` and `Document Folder` types applies wherever a folder can show up in a
response: the `parent`, `children` and `_siblings` fields, relations, relation editables of documents, element
properties and `getDocument`. The `getObjectFolder` and `getDocumentFolder` queries are only part of the schema if
the setting is enabled.

If the setting is disabled, a folder of that type resolves to `null` (or is left out of a list of elements), the same as
an element that the workspaces do not allow to read. This does not depend on the workspaces and is also true if the
permission check of the endpoint is skipped.

Independently of that, a folder getter resolves to `null` for an unpublished element it reaches, and so does the
`parent` field, unless the `Expose Unpublished Elements` security setting of the endpoint is enabled. This applies to
`getDocumentFolder`, because a document folder can itself be unpublished, and to `getObjectFolder`, because neither
getter restricts the type of the element its `id` or `fullpath` addresses: `getObjectFolder` therefore answers `null`
for an unpublished data object addressed through it. `getAssetFolder` is unaffected by that setting, because an asset
has no published state.
