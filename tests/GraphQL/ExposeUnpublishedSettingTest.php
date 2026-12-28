<?php

declare(strict_types=1);

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Bundle\DataHubBundle\Tests\GraphQL;

use Codeception\Test\Unit;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\WorkspaceHelper;
use Pimcore\Model\Asset;
use Pimcore\Model\DataObject;
use Pimcore\Model\Document;
use Symfony\Component\Yaml\Yaml;

/**
 * Decision matrix: element kind x published state x exposeUnpublished.
 * Unpublished objects and documents are hidden only while the setting is off; assets are never hidden.
 *
 * What the resolvers do with that decision is covered by
 * {@see \Pimcore\Bundle\DataHubBundle\Tests\Model\ExposeUnpublishedResolverTest}, which needs a database.
 */
class ExposeUnpublishedSettingTest extends Unit
{
    private const TRANSLATION_KEY = 'data-hub.security.expose-unpublished';

    private const LOCALES = ['de', 'en', 'es', 'fr', 'it', 'nl', 'no', 'pl', 'sv'];

    public function testSettingDefaultsToFalseAndReadsStoredValue(): void
    {
        $this->assertFalse($this->configuration(['security' => []])->exposeUnpublished());
        $this->assertFalse($this->configuration([])->exposeUnpublished());
        $this->assertTrue($this->configuration(['security' => ['exposeUnpublished' => true]])->exposeUnpublished());
        $this->assertFalse($this->configuration(['security' => ['exposeUnpublished' => false]])->exposeUnpublished());
    }

    /**
     * The `security` section is stored as given and validated only as being an array, so the getter
     * parses the stored value and every caller of it gets a boolean rather than whatever the key holds.
     * A truthy-cast read would turn the string `"false"` — which a JSON payload to the Studio update
     * path can store — into an open gate, so anything that is not an unambiguous true reads as false.
     *
     * @dataProvider storedValues
     */
    public function testSettingIsReadAsABoolean(mixed $stored, bool $expected): void
    {
        $configuration = $this->configuration(['security' => ['exposeUnpublished' => $stored]]);

        $this->assertSame($expected, $configuration->exposeUnpublished());
    }

    /**
     * @return array<string, array{0: mixed, 1: bool}>
     */
    public static function storedValues(): array
    {
        return [
            'boolean true' => [true, true],
            'boolean false' => [false, false],
            'the string false' => ['false', false],
            'the string true' => ['true', true],
            'the string 0' => ['0', false],
            'the string 1' => ['1', true],
            'the empty string' => ['', false],
            'integer 0' => [0, false],
            'integer 1' => [1, true],
            'an integer that is neither' => [2, false],
            'null' => [null, false],
            'an array' => [['exposeUnpublished' => true], false],
        ];
    }

    public function testSettingRoundTripsThroughStoredConfiguration(): void
    {
        $configuration = $this->configuration([
            'security' => ['exposeUnpublished' => true, 'method' => 'datahub_apikey'],
        ]);

        $this->assertTrue($configuration->getConfiguration()['security']['exposeUnpublished']);
    }

    /**
     * @return array<string, array{0: object, 1: bool, 2: bool}>
     */
    public function hiddenProvider(): array
    {
        $unpublishedObject = new DataObject\Concrete();
        $unpublishedObject->setPublished(false);
        $publishedObject = new DataObject\Concrete();
        $publishedObject->setPublished(true);
        $unpublishedDocument = new Document\Page();
        $unpublishedDocument->setPublished(false);
        $publishedDocument = new Document\Page();
        $publishedDocument->setPublished(true);

        return [
            'unpublished object, off' => [$unpublishedObject, false, true],
            'unpublished object, on' => [$unpublishedObject, true, false],
            'published object, off' => [$publishedObject, false, false],
            'unpublished document, off' => [$unpublishedDocument, false, true],
            'unpublished document, on' => [$unpublishedDocument, true, false],
            'published document, off' => [$publishedDocument, false, false],
            'object folder, off' => [new DataObject\Folder(), false, false],
            'asset folder, off' => [new Asset\Folder(), false, false],
            'asset, off' => [new Asset(), false, false],
        ];
    }

    /**
     * @dataProvider hiddenProvider
     */
    public function testUnpublishedElementIsHiddenOnlyWhileSettingIsOff(
        object $element,
        bool $expose,
        bool $hidden
    ): void {
        $configuration = $this->configuration(['security' => ['exposeUnpublished' => $expose]]);

        $this->assertSame($hidden, WorkspaceHelper::isHiddenAsUnpublished($element, $configuration));
    }

    public function testMissingConfigurationHidesUnpublishedElement(): void
    {
        $document = new Document\Page();
        $document->setPublished(false);

        $this->assertTrue(WorkspaceHelper::isHiddenAsUnpublished($document, null));
    }

    public function testNewKeyIsTranslatedInEveryLocale(): void
    {
        foreach (self::LOCALES as $locale) {
            $translations = Yaml::parseFile(__DIR__ . '/../../src/Resources/translations/studio.' . $locale . '.yaml');

            $this->assertArrayHasKey(self::TRANSLATION_KEY, $translations, $locale);
            $this->assertNotSame('', trim((string) $translations[self::TRANSLATION_KEY]), $locale);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function configuration(array $data): Configuration
    {
        $configuration = new Configuration('graphql', '/1', 'datahub-expose-unpublished-test');
        $configuration->setConfiguration($data);

        return $configuration;
    }
}
