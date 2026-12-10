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

// The field definition types the fixtures use are the known ones
const KNOWN_FIELDTYPES = new Set(['input', 'classificationstore'])
const registry = {
  hasDynamicType: () => false,
  getDynamicType: (name: string) => KNOWN_FIELDTYPES.has(name) ? {} : undefined
}

// One instance for every call, as the container hands out one registry
export const useInjection = (): typeof registry => registry

// One stable instance, as the store hands out one dispatch: a fresh identity per render would
// re-run every effect depending on it. It hands an RTK Query thunk straight back, so
// `await dispatch(initiate(...))` resolves to what the endpoint answered.
const dispatch = <T, >(action: T): T => action

export const useAppDispatch = (): typeof dispatch => dispatch
