import { type TableViewportDescriptor } from '../connection/HilosConnection.js'
import {
  FIELD_ANCHOR,
  FIELD_ANCHOR_DIRECTION,
  FIELD_PAGE_INDEX,
} from '../protocol/constants.js'

/** Write the address shared by viewport requests and subscription windows. */
export function tableWindowWireAddress(descriptor: TableViewportDescriptor) {
  if (descriptor.pageIndex !== null) {
    return { [FIELD_PAGE_INDEX]: descriptor.pageIndex }
  }

  return {
    [FIELD_ANCHOR]: descriptor.anchor,
    [FIELD_ANCHOR_DIRECTION]: descriptor.anchorDirection,
  }
}
