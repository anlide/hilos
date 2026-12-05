// Mount the framework Change Log page with the project context.
import { ChangeDetectionStrategy, Component } from '@angular/core'
import { HilosChangeLogArchivePage } from '@hilos/angular/admin/change-log'
import { hilosChangeLogContext } from './hilosChangeLogContext.js'
@Component({
  selector: 'app-change-log-archive',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [HilosChangeLogArchivePage],
  template: `<hilos-change-log-archive-page [context]="context" />`,
})
export class ChangeLogArchive {
  protected readonly context = hilosChangeLogContext
}
