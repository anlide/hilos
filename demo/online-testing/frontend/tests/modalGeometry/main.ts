import { provideBrowserGlobalErrorListeners } from '@angular/core'
import { bootstrapApplication } from '@angular/platform-browser'

import { ModalGeometryFixture } from './ModalGeometryFixture.js'

bootstrapApplication(ModalGeometryFixture, {
  providers: [provideBrowserGlobalErrorListeners()],
}).catch((error: unknown) => console.error(error))
