# Upgrade Notes

## 2.4.11
- [GraphQL] `getObjectFolder`, `getAssetFolder` and `getDocumentFolder` now return `null` when the id or full path
resolves to an element that is not a folder of that type. The folder tree fields `children`, `_siblings` and `parent`
and the document `translations.target` now leave out non-folder assets unless the Asset or Asset Listing read setting
is enabled, and non-folder documents unless the Document read setting is enabled. Clients that loaded other elements
through these folder entry points now get `null` or shorter lists.
- [GraphQL] The `domain` argument of `getTranslation` only accepts translation domains registered in
`pimcore.translations.domains` (with an existing translations table), like `getTranslationListing`. Any other value is
rejected with the error `Unknown translation domain` instead of resolving to an empty result.
- [GraphQL] For internal document links (`document_editableLink_data`) whose target is outside the endpoint's workspace,
`internalType`, `internalId` and `path` now return `null`, like the already guarded `target` field.
- [Configuration] API keys declared as `%env(...)%` placeholders in a configuration's YAML file (in the write target
directory) are no longer resolved in the configuration detail (Studio and classic) and in exports; the placeholder is
returned instead. Saving or cloning such a configuration keeps the placeholder in the YAML file instead of writing the
resolved key. Request data (Studio update, classic save, both imports) can no longer set an API key containing `%env(`,
other than posting back the configuration's own placeholders; it is refused with the error `environment placeholders
can only be set in the configuration file`. Importing an export of a configuration with env-backed API keys is therefore
refused for that key: replace the placeholder with a key, or set the placeholder in the YAML file. The API key
minimum-length error no longer contains the key.
- [Configuration] Workspace entries of configurations other than GraphQL (e.g. webhooks, file export) are no longer
removed when their folder is deleted or when their path cannot be resolved on save; such entries stay in the
configuration and match nothing. GraphQL configurations still drop them. Workspace lists that were emptied this way
before the update cannot be restored automatically: check the workspaces of these configurations and restore them by
hand. Renaming or moving a folder now only rewrites the workspace entry of that folder and the entries below it (leading
path prefix on a folder boundary); entries that only contain the path elsewhere are no longer changed.
- [Configuration] The name of a new configuration (add, clone and import, in Studio and in the classic admin UI) may
only contain letters, digits, `_` and `-`. Other names are refused (HTTP 422 in Studio, `success: false` in the classic
admin UI). Existing configurations with other names keep loading and saving, but a configuration whose name contains
`/`, `\` or `..` can no longer be saved: rename it or remove it from the configuration storage by hand. When syncing
workspace paths after an element rename, move or delete fails for one configuration, the other configurations are still
updated. The classic clone and import actions now refuse to run when configurations are not writeable.

## 2.4.9
- [GraphQL] Mutations now only act on the element type they were generated for. `update<Class>` / `delete<Class>`
only update or delete data objects (and variants) of `<Class>`; for objects of other classes or for object folders
they return `success: false` with the message `Unknown id or fullpath`. `deleteAsset` / `deleteDocument` no longer
delete folders, use `deleteAssetFolder` / `deleteDocumentFolder` instead. `update<Type>Folder` / `delete<Type>Folder`
only act on folders of their type.

## 2.4.7
- [GraphQL] The `filter` argument of `getAssetListing` and the data object listing queries only accepts the documented
JSON syntax: an object, or an array of objects, at every level (including inside `$and` / `$or` and field arrays).
Any other value, such as a plain JSON string, is rejected with the error `invalid filter: conditions must be JSON objects`
instead of being added to the listing condition. Filters written in the documented syntax are not affected.
See [Filtering](../10_GraphQL/04_Query/10_Filtering.md).

## 2.2.0
- [MutationType] Added system field `key` as an optional argument for data object mutation

## 2.0.0

- [General] Marked several classes as internal and/or final.
- [General] Added timezone indication for date and datetime fields in the GraphQL schema, including creation and modification date.
Therefore, the type of both date fields in the GraphQL schema have changed from `int` (timestamp) to `string`.
- [Operator] Removed merge operator
- [Command] Removed RebuildDefinitionsCommand (`datahub:graphql:rebuild-definitions`), use RebuildWorkspacesCommand (`datahub:graphql:rebuild-workspaces`) instead.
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
