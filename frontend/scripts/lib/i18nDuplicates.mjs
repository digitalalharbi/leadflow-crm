// Finds a key written twice in one object literal, at any depth. The second silently replaces the first (TS1117), which is
// how a second top-level `wsla` object once broke develop. Shared by check-i18n.mjs and review-lane.mjs.
import ts from 'typescript'

export function findDuplicateKeys(text, name = 'file.ts') {
  const out = []
  const source = ts.createSourceFile(name, text, ts.ScriptTarget.Latest, true, ts.ScriptKind.TS)
  const visit = (node, path) => {
    if (ts.isObjectLiteralExpression(node)) {
      const seen = new Map()
      for (const p of node.properties) {
        if (!p.name || ts.isComputedPropertyName(p.name)) continue
        const key = ts.isIdentifier(p.name) || ts.isStringLiteral(p.name) || ts.isNumericLiteral(p.name) ? p.name.text : p.name.getText(source)
        const { line } = source.getLineAndCharacterOfPosition(p.name.getStart(source))
        if (seen.has(key)) out.push(`${name}:${line + 1} duplicate key "${[...path, key].join('.')}" (first at line ${seen.get(key)})`)
        else seen.set(key, line + 1)
        if (ts.isPropertyAssignment(p)) visit(p.initializer, [...path, key])
      }
      return
    }
    ts.forEachChild(node, (c) => visit(c, path))
  }
  visit(source, [])
  return out
}
