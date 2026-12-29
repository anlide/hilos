import process from 'node:process'
import { program } from 'playwright/lib/program'

// Playwright slices the parsed file filters by the number of raw tokens after
// the first "--". Apply that slice before the runner adds its phase options.
function prepareArguments(command, filters, argv) {
  const dashDash = argv.indexOf('--')
  const tailLength = dashDash < 0 ? 0 : argv.length - 1 - dashDash
  const fileFilters = filters
    .slice(0, filters.length - tailLength)
    // Keep a leading dash positional and preserve the regex and location.
    .map((filter) => (filter.startsWith('-') ? `(?:)${filter}` : filter))

  const options = command.options.flatMap((option) => {
    const key = option.attributeName()
    if (key === 'addReporter' || command.getOptionValueSource(key) !== 'cli')
      return []
    const flag = option.long ?? option.short
    const value = command.getOptionValue(key)
    // Attached values stay with their option when the runner edits phase flags.
    if (Array.isArray(value)) return value.map((item) => `${flag}=${item}`)
    if (typeof value === 'string') return [`${flag}=${value}`]
    return [flag]
  })
  return [...fileFilters, ...options]
}

const argv = process.argv.slice(2)
const command = program.commands.find((entry) => entry.name() === 'test')

// Use the pinned Playwright CLI to distinguish options from their values and
// handle help and invalid arguments. The shared runner still executes the tests.
let filters = []
command.action((fileFilters) => {
  filters = fileFilters
})
program.parse(['test', ...argv], { from: 'user' })
const { addReporter, passWithNoTests } = command.opts()
if (passWithNoTests) {
  process.stderr.write(
    'Component stands require a nonempty test selection. Remove --pass-with-no-tests.\n',
  )
  process.exit(1)
}

const selectionReporter = './nonempty-selection-reporter.ts'
const reporters = addReporter
  ? `${addReporter},${selectionReporter}`
  : selectionReporter
process.argv.splice(
  2,
  argv.length,
  ...prepareArguments(command, filters, argv),
  `--add-reporter=${reporters}`,
)
