import { Component } from '@angular/core'
import { HilosPages } from '@hilos/core/base'
import { HilosView } from '@hilos/angular/base'
import { PAGE_PRODUCT } from '../keys.js'
import { Goods, Summary } from './goods.js'

@Component({
  selector: 'app-root',
  imports: [HilosView],
  template: `<hilos-view [pages]="pages" />`,
})
export class App {
  readonly pages = {
    [PAGE_PRODUCT]: Goods,
    [HilosPages.HOME]: Goods,
    section: Summary,
  }
}
