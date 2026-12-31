---
title: Upgrade Notes
description: Breaking changes and migration steps per release.
---

# Upgrade Notes

## Upgrade to 2027.1.0
- [Configuration] API keys declared as `%env(...)%` placeholders in a configuration's YAML file (in the write target
directory) are no longer resolved in the configuration detail and in exports; the placeholder is returned instead.
Saving or cloning such a configuration keeps the placeholder in the YAML file instead of writing the resolved key.
Request data (Studio update and import) can no longer set an API key containing `%env(`, other than posting back the
configuration's own placeholders; it is refused with the error `environment placeholders can only be set in the
configuration file`. Importing an export of a configuration with env-backed API keys is therefore refused for that key:
replace the placeholder with a key, or set the placeholder in the YAML file. The API key minimum-length error no longer
contains the key.

### GraphQL
- [General] Reading an unpublished data object or document is now answered like reading one that does not exist, and
`published: false` on a data object listing is refused with an error; enable `Expose Unpublished Elements` on the
endpoint's `Security` tab to restore the previous behavior.
- [Classification Store] Added: the `getClassificationstoreConfiguration` and `getClassificationstoreConfigurationListing` root queries, which publish the store configuration of the stores the endpoint's published classes reach (collections, groups, sub groups, keys, their labels and custom metadata) and are switched on per endpoint by the new `Classification Store Configuration` and `Classification Store Custom Metadata` read settings. Both settings are off by default, so existing endpoints and queries are not affected. See [Classification Store Configuration](../10_GraphQL/04_Query/12_Classification_Store_Configuration.md).
- [Classification Store] Removed: `csGroup.id` and the `id` of the `csFeature*` types and `csFeatureInterface`, read `identifier` instead.
- [General] With the `exception` not allowed policy, the denial error no longer names the element's path: it reads
`access denied` (a denying `PermissionEvents::PRE_CHECK` listener, or no element) or `<permission> access for
<element type> denied`, for example `delete access for asset denied`. Id and path are written to the log (level `info`).
The `message` of a failed create, update or delete mutation result no longer carries the text of a database or PHP
error; it reads `creating failed`, `saving failed`, `updating failed` or `deleting failed` and the error is logged.
Clients that compare these texts need to be adjusted. Validation and other error texts are unchanged.

## Upgrade to 2026.4.1
- [GraphQL] Renderlet editable targets outside the endpoint's workspace now resolve to `null`, including the
renderlet's `id`, `type` and `subtype`.

## Upgrade to 2026.4.0
- [GraphQL] The `domain` argument of `getTranslation` only accepts translation domains registered in
`pimcore.translations.domains` (with an existing translations table), like `getTranslationListing`. Any other value is
rejected with the error `Unknown translation domain` instead of resolving to an empty result.
- [GraphQL] For internal document links (`document_editableLink_data`) whose target is outside the endpoint's workspace,
`internalType`, `internalId` and `path` now return `null`, like the already guarded `target` field.

### Studio
- A column configuration re-saved through the column editor now stores the field's type where it stored the field's name, and no type at all for a column whose field the class no longer offers. This can change the shape of a published export and require a reindex for the columns affected; configurations that are not re-saved are unchanged.

### GraphQL
- Added a `keys` argument to the `metadata` field of assets and to the link `metadata` of advanced many-to-many (object) relations. It takes a list of metadata names (asset) or column names (relation) and returns only those; without it everything is returned, as before. This is a purely additive schema change; existing queries are not affected.
- Added the `focalPoints` field to the asset type. For images with a focal point set in the asset editor it returns `{x, y}` as percentages (`Float`, `0`–`100`) of the image width/height, read from the asset's `focalPointX`/`focalPointY` custom settings; it is `null` for images without a focal point and for all other asset types. This is a purely additive schema change; existing queries are not affected.
- The result messages of denied create mutations now name the requested parent, e.g. `not allowed to create object Car in parent path '/shop'` or `... in parent id 5` (create object, asset, document and object/asset/document folder). The create-folder messages (`not allowed to create assetfolder`, ...) also lost their trailing space. Clients that compare these messages exactly need to adjust.
- The `read` settings of `Object Folder` and `Document Folder` are now applied in every position a folder can show up. A folder of a disabled type resolves to `null` (or is left out of a list) in `parent`, `children` and `_siblings`, relations, relation editables of documents and element properties. Before, relations and the document tree returned the folder anyway, and unions of element properties could fail with a schema error for such a folder. Endpoints that rely on folders being returned from these positions have to enable the `read` setting of the `Object Folder` / `Document Folder` type. See [Folder Read Settings](../10_GraphQL/01_Configuration/02_Schema_Settings.md#folder-read-settings).
- Classification Store groups and keys now publish their configuration `identifier` next to `id`. This is a purely additive schema change; existing queries are not affected. `id` is deprecated on `csGroup`, on the `csFeature*` types and on `csFeatureInterface` and is removed in 2027.1, so introspection only lists it with `includeDeprecated: true`. See [Classification Store](../10_GraphQL/04_Query/11_Query_Samples/08_ClassificationStore.md).
- Classification Store keys of the types previously omitted from `features` (images, links, geo types, relations and others) are now published there, and the `csFeature` union gains one member per type. This is a purely additive schema change; see [Classification Store](../10_GraphQL/04_Query/11_Query_Samples/08_ClassificationStore.md) for the types that remain unsupported.
- Thumbnails of image editables with a user selected crop are now cropped. For a `document_editableImage` whose crop area was set in the editor, the thumbnail fields (`fullpath`, `data`, `srcset`, `dimensions` and `resolutions` with a `thumbnail` argument) apply that area, the way the frontend does. Without a `thumbnail` argument `fullpath` still returns the original image. Clients that already read the `crop` field and crop the thumbnail themselves must stop doing so, otherwise the crop is applied twice. The `resolutions` of a `srcset` entry now follow the requested `format` argument like the `srcset` urls do (before they were always in the original format).
- [Classification Store] Added: GraphQL now supports the Classification Store, its qualified values (language, variant, position) can be read and written, and a store field is writable through the mutation.
- Classification Store keys of the types `numericRange`, `quantityValueRange`, `dateRange`, `table` and `user` are now published in `features` and accepted by the mutation, each as one new member of the `csFeature` union. `password` and `encryptedField` keys stay unpublished and unwritable. This is a purely additive schema change; existing queries are not affected. See [Classification Store](../10_GraphQL/04_Query/11_Query_Samples/08_ClassificationStore.md).
- `getAssetListing` and the data object listing queries now apply workspaces by whole folder names: a workspace on `/shop` still covers `/shop`, everything below it and the folders above it, but no longer a folder such as `/shop-internal`. Listing results and `totalCount` can change where one folder name starts with another. Endpoints that need such a folder listed have to add a workspace for it.

### GraphQL: a denying `PermissionEvents::PRE_CHECK` listener is now honoured with the default not allowed policy

`WorkspaceHelper::checkPermission()` ignored `$event->setIsGranted(false)` of a `PermissionEvents::PRE_CHECK` listener
unless the not allowed policy was `NOT_ALLOWED_POLICY_EXCEPTION`. With the default `NOT_ALLOWED_POLICY_NULL` the denial
is now applied too: the element is treated like one denied by the workspaces (omitted from lists, `success: false` for
mutations, `null` from `getAsset`/`getDocument`, an error from `getObject`; a denied image of an image editable in a
document create or update is cleared without failing the mutation). Projects that register a denying listener and
relied on the denial being ignored see elements disappear. A listener still cannot grant access that the workspaces
deny.

## Upgrade to 2026.3.10

### GraphQL
- Single-element queries (by id or path, folders, relations) and mutations now follow the most specific workspace of the configuration, like the listings: of the workspaces on an element and its parent folders, the one with the longest path decides each right. A workspace row is complete, settings that are not checked in it are not inherited from a parent workspace. Configurations with a more specific workspace that only checks some rights need the other rights checked there too, if they are intended.
- The delete mutations (`delete<Class>`, `deleteAsset`, `deleteDocument` and the folder deletes) remove an element together with everything below it. They are refused when a workspace of the configuration below the element does not grant `delete`. To delete such a tree, grant `delete` on that workspace too.

## Upgrade to 2026.3.4

### GraphQL
- The generated `update<Class>` / `delete<Class>` mutations only act on data objects (and variants) of `<Class>`; for objects of other classes or for object folders they return `success: false` with the message `Unknown id or fullpath`. `deleteAsset` / `deleteDocument` no longer delete folders, use `deleteAssetFolder` / `deleteDocumentFolder` instead.
- The `updateAsset` mutation now follows the workspace of the configuration, like `updateObject` and `updateAssetFolder`: the `update` right is required on the asset, and moving it to a new `parentId` additionally requires the `create` right on the new parent. Without the right the mutation answers with `success: false` (or throws with the exception policy enabled). Configurations whose asset workspace entries are narrower than the assets they update through `updateAsset` need wider entries if that access is intended.
- The mutations that move or create elements apply the workspace to the target parent as well: `updateAssetFolder`, `updateObjectFolder` and `updateDocumentFolder` only act on folders and require the `create` right on a new `parentId`; `deleteAssetFolder`, `deleteObjectFolder` and `deleteDocumentFolder` only delete folders and no longer delete other elements; `updateObject` checks the `update` right on the object where it is and now requires the `create` right on a new `parentId` instead of the `update` right (a move into a folder with `create` but no `update` is accepted, a move of an object without `update` where it is now is refused), before changing anything; `createAsset` requires the `create` right on a `parentId` given inside `input` too. Requests that relied on moving or creating elements outside the workspace now answer with `success: false`.
- The `filter` argument of `getAssetListing` and the data object listing queries only accepts the documented JSON syntax: an object, or an array of objects, at every level (including inside `$and` / `$or` and field arrays). Any other value, such as a plain JSON string, is rejected with the error `invalid filter: conditions must be JSON objects` instead of being added to the listing condition. Filters written in the documented syntax are not affected. See [Filtering](../10_GraphQL/04_Query/10_Filtering.md).
- The children of a `Block` field inside `Localized Fields` that resolve their own value (for example `Date` and relation fields) are now read in the language requested with the `language` argument of the block field, like the other children. Before, they came from the current locale instead of the requested language, so one block row could mix languages. Queries that request a language for such a block now return the values for that language, including `getFallbackLanguageValue` like the other children.

## Upgrade to 2026.3.0

### GraphQL
- Added GraphQL query support for the `Renderlet` document editable. Document queries now expose renderlet editables through the new `document_editableRenderlet` type with the fields `_editableType`, `_editableName`, `id`, `type`, `subtype` and `relation` (the referenced element, resolved as an `anytarget`). This is a purely additive schema change; existing queries are not affected. Note that the `type` field returns the element type of the referenced target (`asset`, `document` or `object`), and unpublished targets resolve to `null` (consistent with the `Relation` editable).

## Upgrade to 2026.2.8

### Frontend Build Ships as a Packaged Archive

The compiled Studio frontend is no longer committed as an expanded
`src/Resources/public/studio/build/` directory. It now ships as a single archive
(`build-dist/build-<id>.zip`) that is extracted into
`src/Resources/public/studio/build/` automatically during cache warmup.

The already-required `pimcore/studio-ui-bundle` `^2026.2.5` provides the archive
extraction, so no dependency change is needed.

> **Note:** Read-only filesystem deployments must run `bin/console cache:warmup`
> (or `cache:clear`) during the build/deploy phase while the bundle directory
> (usually under `vendor/`) is still writable. Standard Pimcore deployments
> already do this. When `assets:install` runs in copy mode, run `cache:warmup`
> before it, otherwise no frontend assets are copied. If the filesystem becomes
> read-only before the first warmup, the bundle fails with
> `BuildArchiveNotWritableException` because there is no build to serve.

## Upgrade to 2026.2.6

### GraphQL: `unit` of `QuantityValue` / `InputQuantityValue` is now `null` when no unit is set

Quantity value fields without a selected unit previously returned the `unit` field as an object whose
subfields were all `null` (e.g. `"unit": {"id": null}`). It is now `null` as the (nullable) schema
definition implies:

```json
{ "length": { "value": 8500, "unit": null } }
```

Clients that access `unit` subfields unconditionally (e.g. `data.length.unit.id`) have to null-check
`unit` first.

## Upgrade to 2026.1.0

### PHP & Symfony Version Requirements
- Added support for `PHP` `8.5`.
- Removed support for `PHP` `8.3` and Symfony `v6`.
- Minimum required Symfony version is now `^7.2` (dev: `^7.4` for `symfony/runtime`).

### Removed ExtJS / Admin Classic UI
- Removed all ExtJS-based frontend JavaScript files (`src/Resources/public/js/`), including the full configuration UI, field dialog, adapters, workspace editors, query and mutation operators.
- Removed `ConfigController` (previously provided the classic admin config API at `/pimcore-datahub-webservices/explorer/{clientname}` and related actions).
- Removed `GraphQLExplorerController` (previously served the ExtJS-based GraphQL Explorer at `/pimcore-datahub-webservices/explorer/{clientname}`).
- Removed `AdminListener` (no longer needed without classic admin integration).
- Removed `StudioRouteLoader`: Studio routes are now registered directly via `routing.yml` using attribute-based routing.
- Removed `ExportService` and `ImportService` (classic admin import/export, not related to Studio).
- `PimcoreDataHubBundle` no longer implements `PimcoreBundleAdminClassicInterface` or `DependentBundleInterface` and no longer uses `BundleAdminClassicTrait`.
- Removed dependency on `pimcore/admin-ui-classic-bundle` and `pimcore/compatibility-bridge-v10` from `composer.json`.

### Routing Changes
- The Studio routing entry has been renamed from `pimcore_statistics_explorer_studio` to `pimcore_data_hub_studio`. Update any references in custom routing configurations accordingly.
- The separate `studio_routing.yaml` file has been removed; Studio routes are now defined directly in `routing.yml`.

### Studio Integration
- Added full Studio UI integration for GraphQL configurations (browse, create, edit, clone, delete, import, export).
- New Studio REST API endpoints added under `/pimcore-studio/api/bundle/data-hub/config/...` (collection, add, get, update, clone, delete, import, export).
- New Studio REST API endpoints added: GraphQL Explorer URL (`/pimcore-studio/api/bundle/data-hub/graphql/explorer-url/{name}`), thumbnails, and user permissions.
- New interfaces introduced for Studio services:
  - `ConfigurationServiceInterface` (`src/Service/Studio/ConfigurationServiceInterface.php`)
  - `ConfigurationHydratorInterface` (`src/Hydrator/ConfigurationHydratorInterface.php`)
  - `ConfigurationDehydratorInterface` (`src/Hydrator/ConfigurationDehydratorInterface.php`)
  - `ConfigurationDetailHydratorInterface` (`src/Hydrator/ConfigurationDetailHydratorInterface.php`)
  - `GraphQLExplorerServiceInterface` (`src/Service/Studio/GraphQLExplorerServiceInterface.php`)
  - `ThumbnailHydratorInterface` (`src/Hydrator/ThumbnailHydratorInterface.php`)
  - `ThumbnailServiceInterface` (`src/Service/Studio/ThumbnailServiceInterface.php`)
  - `PermissionUserHydratorInterface` (`src/Hydrator/PermissionUserHydratorInterface.php`)
  - `UserServiceInterface` (`src/Service/Studio/UserServiceInterface.php`)
- New pre-response events dispatched before Studio API responses:
  - `ConfigurationEvent`, `ConfigurationDetailEvent`, `PermissionUserEvent`, `ThumbnailEvent`

### New GraphQL Events
- Added `ListingEvents::PRE_BUILD` event dispatched before building GraphQL query listings. Implement a listener on this event to modify listing arguments before the query is executed.

### Return Type and PHPDoc Changes
- `PimcoreDataHubBundle::getInstaller()` return type changed from `?InstallerInterface` to `InstallerInterface` (non-nullable).
- `ElementPropertyType::resolveType()` return type changed from `ObjectType|string|callable|Deferred|null` to `ObjectType|callable|null`: `string` and `Deferred` removed from union.
- `HotspotMetadataType::resolveType()` return type changed from `ObjectType|string|callable|Deferred|null` to `ObjectType|callable|null`: `string` and `Deferred` removed from union.
- `DocumentType::resolveType()` return type changed from `callable|Deferred|ObjectType|null|string` to `callable|ObjectType|null`.
- `AbstractOperator::$children` property PHPDoc type changed from `ConfigElementInterface[]` to `array`: `ConfigElementInterface` from `Pimcore\DataObject\GridColumnConfig` is no longer referenced.
- `AbstractOperator::getChildren()` return PHPDoc changed from `ConfigElementInterface[]` to `array`.
- `Service::buildOperator()` parameter PHPDoc changed from `ConfigElementInterface` to `array`.
- `ReverseManyToManyObjects::resolve()` return PHPDoc changed from `array|null` to `array`.
- `ElementMetadataKeyValuePairInputType::getInstance()` return PHPDoc changed from `ElementMetadataKeyValuePairInputType|null` to `ElementMetadataKeyValuePairInputType`.
- `ClassificationstoreFeatureQueryTypeGenerator\Date::getFieldType()` return PHPDoc changed from `DateType|null` to `DateType`.
- `Thumbnail::getLabeledValue()` and `ThumbnailHtml::getLabeledValue()` return PHPDoc changed from `\stdClass|null` to `\stdClass`.
- `DateFormatter::format()` return PHPDoc changed from `Carbon|int|string` to `int|string`.
- `Link::resolveValue()`, `Link::resolveHref()`, `Link::resolveTarget()`, `Link::resolveLinkValue()` return PHPDoc changed from `string|null` / `null` to `mixed`.

### Dependency Updates
- Removed Doctrine `enum` type mapping. The custom `enum: string` mapping is no longer required in Doctrine configuration.

## 2026.2.0
- [MutationType] Added system field `published` as an optional argument for data object mutation

## 2.2.0
- [MutationType] Added system field `key` as an optional argument for data object mutation

## 2.0.0

- [General] Marked several classes as internal and/or final.
- [General] Added timezone indication for date and datetime fields in the GraphQL schema, including creation and modification date.
Therefore, the type of both date fields in the GraphQL schema have changed from `int` (timestamp) to `string`.
- [Operator] Removed merge operator
- [Command] Removed RebuildDefinitionsCommand (`datahub:graphql:rebuild-definitions`), use RebuildWorkspacesCommand (`datahub:configuration:rebuild-workspaces`) instead.
- [Config] Removed DatahubConfigLocator class
- [Config] Removed support for legacy config file (`datahub-configurations.php`)
- [Config] Removed `getConfigModificationDate` from config dao.
- [Config] Removed sql query config field
- [QueryType] `args['path']` will no longer be supported, use `args['fullpath']` instead.
- [DataType] Generated type names now include the type itself, see https://github.com/pimcore/data-hub/issues/879
- [QueryType] Change type name for `table` definition, now the name also includes the type, see https://github.com/pimcore/data-hub/pull/883
- [DataType] Added numeric-prefix `col` for `table` columns to allow numbers as column names

## 1.8.0
- [General] Dropped support of `pimcore/pimcore` v10. Bumped minimum requirement of `pimcore/pimcore` to `^11.2`
- [General] Replaced Request::get() with explicit input sources.
- [Schema Definition] Added a button to add all definitions except system columns, along with multi drag-and-drop functionality using CTRL+ click to select and drag multiple fields to the configuration.
- [Schema Definition] A category selector with CTRL + click functionality was added, and the issue with deleting the entire configuration has been resolved.

## 1.7.0
- [GraphQL] Deprecated SQL Condition.
- [GraphQL] Added the possibility to disable deprecated SQL Condition.

## 1.6.0
- [General] If you want to use Datahub 1.6 and Pimcore 11, please make sure to require the `pimcore/admin-ui-classic-bundle`.
- [Config Location] Change default directory for configurations to `var/config/data_hub`
- When using Pimcore 11, configurations from `datahub-configurations.php` are no longer used. To migrate those configurations
to the settings store, use the provided `datahub:configuration:migrate-legacy-config` command.
- Added the ability to import and export each type of Datahub configuration.
Be sure to include the `supported_types` configuration in any custom implementation to use the import functionality!
- Added possibility to disable the introspection for GraphQL via configuration tree.

## 1.5.0
- When "Skip Permission Check" is active in a GraphQL configuration, the "Workspaces" settings are also skipped 
- It is possible to add more than one API key per configuration now. Therefore, the API keys get stored as an array
in the configuration. Configurations from previous versions are still supported, but they get converted to the new format
as soon as they get saved.
- Added "Translation Listing" and "Translation" to the Generic Types
