// E2E-BOX-MEASURE, the machine half of the geometry rule in
// docs/agents/frontend/testing-strategy.md: an e2e spec takes a bookmark from
// the shared toolbox, which owns both the measurement and the pixel of slack.
// A raw box hands the spec a fractional number whose exact equality can turn
// a repaint into a false red, or two absent boxes into a false green.
//
// Every e2e root of e2eRoots.ts is judged whole, helpers included: the demos' and
// the component stands'. There is no allowed file: the owner of the measurement
// lives outside these roots, in the shared toolbox.
// Method names reached through an index or an alias are deliberately not read.
import { readFileSync } from 'node:fs'
import { join } from 'node:path'

import ts from 'typescript'

import { scannedE2eFiles } from './e2eRoots.js'

/** Rule id, listed once in automated-checks.md. */
export const E2E_BOX_MEASURE_RULE_ID = 'E2E-BOX-MEASURE'

/** The document that owns the rule; every report line ends with it. */
const DOC = 'docs/agents/frontend/testing-strategy.md'

/** The methods an e2e spec or helper must not call directly. */
const FORBIDDEN_METHODS = ['boundingBox', 'getBoundingClientRect']

/**
 * Reports every direct box measurement this file makes, in source order.
 *
 * @param relativePath Path of the file from the repository root, as it appears in the report
 * @param source Contents of the file
 * @returns One finished report line per offending call
 */
export function checkSource(relativePath: string, source: string): string[] {
  const sourceFile = ts.createSourceFile(
    relativePath,
    source,
    ts.ScriptTarget.Latest,
    true,
  )
  const lines: string[] = []

  const visit = (node: ts.Node): void => {
    if (
      ts.isCallExpression(node) &&
      ts.isPropertyAccessExpression(node.expression) &&
      FORBIDDEN_METHODS.includes(node.expression.name.text)
    ) {
      lines.push(report(sourceFile, relativePath, node))
    }
    ts.forEachChild(node, visit)
  }
  visit(sourceFile)

  return lines
}

/**
 * Reports every direct box measurement in the e2e roots, in path order.
 *
 * @param repositoryRoot Absolute path of the repository root
 * @returns One finished report line per offending call
 */
export function checkRepository(repositoryRoot: string): string[] {
  const lines: string[] = []

  for (const relativePath of scannedE2eFiles(repositoryRoot)) {
    lines.push(
      ...checkSource(
        relativePath,
        readFileSync(join(repositoryRoot, relativePath), 'utf8'),
      ),
    )
  }

  return lines
}

/**
 * @param sourceFile Parsed file the call belongs to
 * @param relativePath Path of the file from the repository root
 * @param call The offending call expression
 * @returns One finished report line
 */
function report(
  sourceFile: ts.SourceFile,
  relativePath: string,
  call: ts.CallExpression,
): string {
  const line =
    sourceFile.getLineAndCharacterOfPosition(call.getStart(sourceFile)).line + 1

  return (
    `${E2E_BOX_MEASURE_RULE_ID} ${relativePath}:${line} — an e2e spec or helper measures` +
    ' geometry through the shared toolbox, not through boundingBox()/getBoundingClientRect(),' +
    ` whose exact number turns a repaint into a false red (see ${DOC})`
  )
}
