# Asset Queries

Asset queries support getting single assets, single asset folders and asset listings. 

## Get Single Asset

Base structure for getting single asset: 

```graphql
{
  getAsset(id: 4) {
  ...
  }
} 
    
```

See also following examples: 
- [Sample GetAsset](./11_Query_Samples/11_Sample_GetAsset.md)
- [Sample Asset Metadata](./11_Query_Samples/12_Sample_Asset_Metadata.md)


## Get Single Asset Folder

Base structure for getting single asset folder (same as for assets): 

```graphql
{
  getAssetFolder(id: 4) {
  ...
  }
} 
    
```

## Get List of Assets

Base structure for getting a list of assets, restricted by IDs: 

```graphql
{
  getAssetListing(ids: "4,5") {
    edges {
    ...
```

See also following examples: 
- [Sample GetAssetListing](./11_Query_Samples/13_Sample_GetAssetListing.md)
 
 
#### Pagination
Pagination can be applied as query parameters.

```graphql
{
  # 'first' is the limit
  # 'after' the offset
  getAssetListing(first: 3, after: 1) {
    edges {
      ...
    }
  }
}
```


#### Simple Sorting
Sorting can be applied as query parameters, for example sort by filename, descending.

```graphql
{
  getManufacturerListing(sortBy: "filename", sortOrder: "DESC") {
    edges {
      node {
        id
        name
      }
    }
  }
}
```

#### Filtering

You can use Pimcore's webservice filter logic as described 
in the Pimcore query filter syntax 
for filtering listing requests.

For details see [filtering documentation page](./10_Filtering.md)


## Localization of Queries
Queries can be localized For details see the [localization documentation page](./08_Localization.md).

## Thumbnails

You can request thumbnails for assets using a simple query like this:

#### Video assets thumbnails

You need to specify the name of the video thumbnail configuration you want to use.
Additionally, you can use the `format` parameter to request a specific format.

```graphql
query {
  getAsset(id:353) {
    id,    
    thumbnail:fullpath(thumbnail: "content"),    
  }
}
```

#### Image assets thumbnails

You need to specify the name of the video thumbnail configuration you want to use.
Use the `format` parameter to request a specific format.
Specifying the `deferred` parameter will defer the thumbnail generation until it gets requested for the first time.

```graphql
query {
  getAsset(id:289) {
    id,    
    thumbnail:fullpath(thumbnail: "events_header", deferred:true)    
  }
}
```

## Adding fields to the `asset` type

Bundles and projects can add their own fields to the GraphQL `asset` type, for example to expose typed asset data
instead of generic lists. Listen to `Pimcore\Bundle\DataHubBundle\Event\GraphQL\AssetTypeEvents::FIELDS`; the event
(`AssetTypeFieldsEvent`) holds the core fields, takes new ones with `addField()` and tells which endpoint is being
built (`getConfiguration()`, `null` outside an endpoint request). The event is dispatched once for every endpoint that
is served, also in a long-running process that serves several endpoints. Core fields cannot be replaced: `addField()`
throws for a name that is already taken, so check `hasField()` first.

To let every endpoint decide on its own whether the fields are exposed, register a
[special entity](../01_Configuration/04_Custom_Permissions.md) and add the fields only if the endpoint enables it.

```php
use GraphQL\Type\Definition\Type;
use Pimcore\Bundle\DataHubBundle\Event\GraphQL\AssetTypeEvents;
use Pimcore\Bundle\DataHubBundle\Event\GraphQL\Model\AssetTypeFieldsEvent;
use Pimcore\Bundle\DataHubBundle\GraphQL\ElementDescriptor;
use Pimcore\Bundle\DataHubBundle\WorkspaceHelper;
use Pimcore\Model\Asset;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

class AssetFieldsSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [AssetTypeEvents::FIELDS => 'onAssetFields'];
    }

    public function onAssetFields(AssetTypeFieldsEvent $event): void
    {
        $enabled = $event->getConfiguration()?->getSpecialEntities()['my_asset_fields']['read'] ?? false;
        if (!$enabled || $event->hasField('license')) {
            return;
        }

        $event->addField('license', [
            'type' => Type::string(),
            // the resolver gets an ElementDescriptor; check the workspace permission like the core fields do
            'resolve' => static function ($value) {
                $asset = $value instanceof ElementDescriptor ? Asset::getById($value['id']) : null;

                return $asset && WorkspaceHelper::checkPermission($asset, 'read')
                    ? $asset->getMetadata('license')
                    : null;
            },
        ]);
    }
}
```
