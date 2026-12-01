/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

type Translate = (key: string, options?: { count?: number }) => string
const t: Translate = (key, options) => options?.count === undefined ? key : `${key}:${options.count}`
export const useTranslation = (): { t: Translate } => ({ t })

export const serviceIds = { 'DynamicTypes/AdvancedGridCellRegistry': 'advanced-grid-cell-registry' }

export const useInjection = (): { hasDynamicType: () => boolean } => ({ hasDynamicType: () => false })
