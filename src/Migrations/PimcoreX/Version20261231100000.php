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

namespace Pimcore\Bundle\DataHubBundle\Migrations\PimcoreX;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Pimcore\Bundle\DataHubBundle\Configuration;

/**
 * Installations that started below Data Hub 1.1 still have the `configuration` column of the workspace tables
 * at 50 characters (the installer creates 80): a longer configuration name is cut off there, and the
 * configuration loses its workspaces. The rows that were cut off are stored under the name with the old length:
 * they move back to the full name when exactly one configuration has a name with that start and none is named
 * like the cut-off name (otherwise the owner is unknown and the rows stay).
 *
 * @internal
 */
final class Version20261231100000 extends AbstractMigration
{
    private const OLD_NAME_LENGTH = 50;

    private const TABLES = [
        'plugin_datahub_workspaces_document',
        'plugin_datahub_workspaces_asset',
        'plugin_datahub_workspaces_object',
    ];

    public function getDescription(): string
    {
        return 'Widen the configuration column of the workspace tables to the maximum configuration name length';
    }

    public function up(Schema $schema): void
    {
        $restore = $this->cutOffNames();

        foreach (self::TABLES as $table) {
            if (!$schema->hasTable($table)) {
                continue;
            }

            $this->addSql(sprintf(
                "ALTER TABLE `%s` MODIFY `configuration` VARCHAR(%d) NOT NULL DEFAULT '0'",
                $table,
                Configuration::MAX_NAME_LENGTH
            ));

            foreach ($restore as $cutOff => $name) {
                $this->addSql(
                    sprintf('UPDATE `%s` SET `configuration` = ? WHERE `configuration` = ?', $table),
                    [$name, $cutOff]
                );
            }
        }
    }

    public function down(Schema $schema): void
    {
        // not needed: narrowing the column would cut off the names again
    }

    /**
     * @return array<string, string> the full name by the name it was cut off to, where that is unambiguous
     */
    private function cutOffNames(): array
    {
        $names = [];
        foreach (Configuration::getList() as $configuration) {
            $names[] = (string) $configuration->getName();
        }

        $byCutOff = [];
        foreach ($names as $name) {
            if (mb_strlen($name, 'UTF-8') > self::OLD_NAME_LENGTH) {
                $byCutOff[mb_substr($name, 0, self::OLD_NAME_LENGTH, 'UTF-8')][] = $name;
            }
        }

        $restore = [];
        foreach ($byCutOff as $cutOff => $fullNames) {
            if (
                count($fullNames) === 1
                && mb_strlen($fullNames[0], 'UTF-8') <= Configuration::MAX_NAME_LENGTH
                && !in_array((string) $cutOff, $names, true)
            ) {
                $restore[(string) $cutOff] = $fullNames[0];
            }
        }

        return $restore;
    }
}
