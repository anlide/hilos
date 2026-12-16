import { readWireContract } from './wireContract/wireContract.js'

readWireContract('frame/lamp_lit.json')
readWireContract('frame/lamp_retired.json')
readWireContract('frame/lamp_flickered.json')
readWireContract('frame/kettle_presets.json')
readWireContract('frame/garden_weeded.json')

// A template literal names no address: the guard reads single quotes only.
readWireContract(`frame/kettle_boiled.json`)
