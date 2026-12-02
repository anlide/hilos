import { Component } from '@angular/core'
import { HilosPageHead, HilosBreadcrumb as Trail } from '@hilos/angular/base'

@Component({
  selector: 'shop-trail',
  imports: [Trail],
  templateUrl: './trail.html',
})
class ProductTrail {}

const TRAIL_IMPORTS = [ProductTrail]

@Component({
  selector: 'shop-goods',
  imports: TRAIL_IMPORTS,
  template: `<shop-trail />`,
})
export class Goods {}

@Component({
  selector: 'shop-summary',
  imports: [HilosPageHead],
  template: `<hilos-page-head />`,
})
export class Summary {}
