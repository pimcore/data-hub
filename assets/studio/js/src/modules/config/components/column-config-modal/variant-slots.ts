/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

/**
 * The columns one Classification Store key is offered as. Mirrors studio's own rule for the object grid
 * (`variantSlotsOf` in studio-ui's classification-store utils, which the SDK does not export): one slot per
 * declared variant in declaration order, then the default slot where the key permits an unqualified value.
 *
 * A key declaring no variants keeps the single column it is offered as today, carrying no `variant` member
 * at all - the member is what tells the backend the column addresses one slot rather than standing for the
 * whole key, and a stored configuration written before variants existed carries none.
 */

/** One variant as a key's layout declares it */
export interface DeclaredVariant {
  name?: string | null
  label?: string | null
}

/** The members of a key's layout a variant column is built from */
export interface VariantDeclaration {
  variants?: DeclaredVariant[] | null
  /** Only an explicit false declines the unqualified value; absent or null permits it, as core does */
  defaultVariant?: boolean | null
  defaultVariantLabel?: string | null
}

/** One column a key is offered as */
export interface VariantSlot {
  /**
   * The variant the column addresses: a declared name, `null` for the default slot of a key that declares
   * variants, and absent where the key declares none and the column names no slot at all.
   */
  variant?: string | null
  /** What tells the slot apart in a row label; absent where it needs none */
  label?: string
}

/** The name a declared variant addresses its values by; a row carrying no name declares none */
export const variantNameOf = (variant: DeclaredVariant): string =>
  typeof variant.name === 'string' ? variant.name.trim() : ''

/** The variants a key declares that a value can address */
export const declaredVariantsOf = (variants: DeclaredVariant[] | null | undefined): DeclaredVariant[] =>
  (variants ?? []).filter((variant) => variantNameOf(variant) !== '')

/** What tells a variant apart: its declared label, else its own name */
const labelOf = (variant: DeclaredVariant): string => {
  const label = variant.label

  return typeof label === 'string' && label !== '' ? label : variantNameOf(variant)
}

/**
 * The slots the key is offered as. An empty declaration yields the one unqualified slot carrying no
 * variant, which is the column the picker adds today.
 */
export const variantSlotsOf = (key: VariantDeclaration): VariantSlot[] => {
  const declared = declaredVariantsOf(key.variants)

  if (declared.length === 0) {
    // a key declaring no named variants keeps its single unqualified column, exactly as it is stored today -
    // unless it declines the unqualified value, in which case it has no slot a column could address
    return key.defaultVariant === false ? [] : [{}]
  }

  const slots: VariantSlot[] = declared.map((variant) => ({ variant: variantNameOf(variant), label: labelOf(variant) }))

  // a key that declines the unqualified value writes no default entry, so a column on it would always be empty
  if (key.defaultVariant !== false) {
    const label = key.defaultVariantLabel

    slots.push({ variant: null, label: typeof label === 'string' && label !== '' ? label : undefined })
  }

  return slots
}

/**
 * What one variant of a key is shown under: the label the key declares for it, else the label the picker
 * reported when it was added, else the name the column itself carries.
 */
export const variantLabelOf = (
  variants: DeclaredVariant[] | null | undefined,
  variant: string,
  picked?: string
): string => {
  const declared = declaredVariantsOf(variants).filter((entry) => variantNameOf(entry) === variant).map(labelOf)[0]

  return declared ?? (picked !== undefined && picked !== '' ? picked : variant)
}
