/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import React from 'react'
import { type GridColumnConfiguration } from '@pimcore/studio-ui-bundle/api/data-object'
import { act, fireEvent, render, screen } from '@testing-library/react'
import { apiState, resetApiState } from './mocks/studio-ui-bundle/api-state'
import { settleKeyLabels } from './settle-key-labels'
import { applyClassificationStoreSelection } from './mocks/studio-ui-bundle/modules-element'
import { type ColumnEditorHandle } from '../src/modules/config/components/column-config-modal/types'
import { BaseColumnEditor } from '../src/modules/config/components/column-config-modal/base-column-editor'
import {
  CLASSIFICATION_STORE_TYPE,
  columnLabel,
  columnIdentity,
  responseIdentity
} from '../src/modules/config/components/column-config-modal/column-identity'
import { variantSlotsOf } from '../src/modules/config/components/column-config-modal/variant-slots'

jest.mock('../src/modules/config/components/column-config-modal/base-column-editor.styles', () => ({
  useStyles: () => ({ styles: {} })
}))

const storeField = {
  key: 'technicalAttributes',
  type: CLASSIFICATION_STORE_TYPE,
  localizable: false,
  group: ['Technical'],
  exportable: true,
  config: { fieldDefinition: { fieldtype: 'classificationstore', storeId: 1, title: 'Technical Attributes' } }
} as unknown as GridColumnConfiguration

const PICK = 'picker-item-technicalAttributes-pick-key'

const NO_COLUMNS: any[] = []

/** The key the demo exercises: two declared variants, and it declines the unqualified value */
const MULTI_VALUE_KEY = {
  groupId: 3,
  id: 4873,
  name: 'Test Variants',
  title: 'Test Variants',
  variants: [{ name: 'Metric', label: 'Metric' }, { name: 'Imperial', label: 'Imperial' }],
  defaultVariant: false
}

const mountEditor = (columns: any[]): React.RefObject<ColumnEditorHandle> => {
  const ref = React.createRef<ColumnEditorHandle>()
  render(
    <BaseColumnEditor
      classDefinitionId='AP'
      columns={ columns }
      entity='AccessoryPart'
      onApply={ () => {} }
      onCancel={ () => {} }
      ref={ ref }
      sourceFieldsRegistryId='source'
      transformersRegistryId='transformers'
    />
  )
  return ref
}

const pickKeys = async (rows: any[]): Promise<void> => {
  fireEvent.click(screen.getByTestId(PICK))
  act(() => { applyClassificationStoreSelection(rows) })
  await settleKeyLabels()
}

beforeEach(() => {
  resetApiState()
  apiState.available = { data: { columns: [storeField] }, isLoading: false }
})

describe('the slots a classification store key is offered as', () => {
  it('is the one unqualified column for a key that declares no variants', () => {
    expect(variantSlotsOf({})).toEqual([{}])
    expect(variantSlotsOf({ variants: [] })).toEqual([{}])
    // a declared row carrying no name addresses nothing, so it declares no slot
    expect(variantSlotsOf({ variants: [{ label: 'Nameless' }] })).toEqual([{}])
  })

  it('is one per declared variant, in declaration order, then the default slot where the key permits it', () => {
    expect(variantSlotsOf({ variants: [{ name: 'Metric' }, { name: 'Imperial', label: 'Imp.' }] })).toEqual([
      { variant: 'Metric', label: 'Metric' },
      { variant: 'Imperial', label: 'Imp.' },
      { variant: null, label: undefined }
    ])
  })

  it('offers no slot at all where a key declines the unqualified value and names no variant', () => {
    // the only slot left would address the value the key refuses to hold, so a column on it is always empty
    expect(variantSlotsOf({ variants: [], defaultVariant: false })).toEqual([])
    expect(variantSlotsOf({ variants: [{ label: 'Nameless' }], defaultVariant: false })).toEqual([])
    // and a key that simply declares nothing keeps its single column, as it is stored today
    expect(variantSlotsOf({ defaultVariant: null })).toEqual([{}])
  })

  it('leaves the default slot out where the key declines the unqualified value', () => {
    expect(variantSlotsOf({ variants: [{ name: 'Metric' }], defaultVariant: false })).toEqual([
      { variant: 'Metric', label: 'Metric' }
    ])
  })
})

describe('picking a multiValue key', () => {
  it('adds one column per declared variant, each naming its own slot', async () => {
    const editor = mountEditor(NO_COLUMNS)

    await pickKeys([MULTI_VALUE_KEY])

    expect(editor.current?.getColumns().map((column) => column.config)).toEqual([
      { groupId: 3, keyId: 4873, variant: 'Metric' },
      { groupId: 3, keyId: 4873, variant: 'Imperial' }
    ])
  })

  it('adds the default slot as a column of its own where the key permits the unqualified value', async () => {
    const editor = mountEditor(NO_COLUMNS)

    await pickKeys([{ ...MULTI_VALUE_KEY, defaultVariant: true }])

    expect(editor.current?.getColumns().map((column) => column.config)).toEqual([
      { groupId: 3, keyId: 4873, variant: 'Metric' },
      { groupId: 3, keyId: 4873, variant: 'Imperial' },
      { groupId: 3, keyId: 4873, variant: null }
    ])
  })

  it('leaves a key declaring no variants as the single column it adds today, carrying no variant member', async () => {
    const editor = mountEditor(NO_COLUMNS)

    await pickKeys([{ groupId: 7, id: 42, name: 'rim' }])

    expect(editor.current?.getColumns().map((column) => column.config)).toEqual([{ groupId: 7, keyId: 42 }])
  })
})

describe('what tells the variant columns apart', () => {
  const t = (key: string): string => key
  const storeKeys = new Map([
    ['3-4873', {
      keyName: 'Test Variants',
      groupName: 'Rims',
      keyTitle: 'Test Variants',
      variants: [{ name: 'Metric', label: 'Metric (m)' }, { name: 'Imperial' }]
    }]
  ])

  it('labels a stored variant column with the label the key declares for that variant', () => {
    const column = { key: 'technicalAttributes', type: CLASSIFICATION_STORE_TYPE, config: { groupId: 3, keyId: 4873, variant: 'Metric' } }

    expect(columnLabel(column, t, { storeKeys })).toBe('Test Variants [Rims] (Metric (m))')
  })

  it('falls back to the variant name where the key declares no label for it', () => {
    const column = { key: 'technicalAttributes', type: CLASSIFICATION_STORE_TYPE, config: { groupId: 3, keyId: 4873, variant: 'Imperial' } }

    expect(columnLabel(column, t, { storeKeys })).toBe('Test Variants [Rims] (Imperial)')
  })

  it('leaves the default slot and a key without variants reading exactly as they do today', () => {
    const slot = { key: 'technicalAttributes', type: CLASSIFICATION_STORE_TYPE, config: { groupId: 3, keyId: 4873, variant: null } }
    const plain = { key: 'technicalAttributes', type: CLASSIFICATION_STORE_TYPE, config: { groupId: 3, keyId: 4873 } }

    expect(columnLabel(slot, t, { storeKeys })).toBe('Test Variants [Rims]')
    expect(columnLabel(plain, t, { storeKeys })).toBe('Test Variants [Rims]')
  })
})

describe('the preview value of a variant column', () => {
  const identityOfColumn = (variant?: string | null): string =>
    columnIdentity({ key: 'technicalAttributes', type: CLASSIFICATION_STORE_TYPE, config: { groupId: 3, keyId: 4873, variant } }, null)

  /** The grid answers one entry per slot, naming the variant after a `#` and the ids in additionalAttributes */
  const identityOfEntry = (key: string): string =>
    responseIdentity({ key, locale: null, additionalAttributes: { groupId: 3, keyId: 4873 } }, true)

  it('is the entry of its own slot, not whichever entry of the key answered last', () => {
    expect(identityOfColumn('Metric')).toBe(identityOfEntry('technicalAttributes.Test Variants#Metric'))
    expect(identityOfColumn('Imperial')).toBe(identityOfEntry('technicalAttributes.Test Variants#Imperial'))
    expect(identityOfColumn('Metric')).not.toBe(identityOfColumn('Imperial'))
  })

  it('reads the variant after the last separator, so a key name carrying one is not split through', () => {
    // the backend builds `<field>.<keyName>#<variant>`, so a `#` in the key name precedes the real separator
    expect(identityOfColumn('Metric')).toBe(identityOfEntry('technicalAttributes.A#B#Metric'))
    expect(identityOfColumn('Metric')).not.toBe(identityOfEntry('technicalAttributes.A#B#Imperial'))
  })

  it('is the unqualified entry for the default slot and for a column naming no slot', () => {
    const unqualified = identityOfEntry('technicalAttributes.Test Variants')

    expect(identityOfColumn(null)).toBe(unqualified)
    expect(identityOfColumn(undefined)).toBe(unqualified)
  })
})
