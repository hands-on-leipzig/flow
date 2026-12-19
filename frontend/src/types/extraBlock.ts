/** Client-side draft key for blocks not yet persisted */
export type DraftableBlock = {
  id?: number
  _clientKey?: string
}

export type ExtraBlockBase = DraftableBlock & {
  plan: number
  first_program: number | null | 0
  name: string
  description: string
  link?: string | null
  active?: boolean
}

export type FreeExtraBlock = ExtraBlockBase & {
  start?: string | null
  end?: string | null
  room?: number | null
  public_time?: boolean
}

export type SlotExtraBlock = ExtraBlockBase & {
  duration: number
}

/** The one block per plan inside the Nachmittag list; its pauses replace the generator's. */
export type OwnAfternoonBlock = {
  active: boolean
  name: string | null
  description: string | null
  link: string | null
  first_program: number
  buffer_before: number
  duration: number
  buffer_after: number
  public_time: boolean
}
