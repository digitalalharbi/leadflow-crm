// Fails when a file under frontend/src imports (relative, ?raw, dynamic import) something outside src or something
// .dockerignore keeps out of the image. Run from the repository root.
import { readFileSync, readdirSync, statSync } from 'node:fs'
import { join, resolve, relative, sep } from 'node:path'

const root = process.cwd()
const src = join(root, 'frontend', 'src')
const ignored = readFileSync(join(root, '.dockerignore'), 'utf8')
  .split('\n').map((l) => l.trim()).filter((l) => l && !l.startsWith('#') && !l.includes('*'))
const walk = (d) => readdirSync(d).flatMap((n) => { const p = join(d, n); return statSync(p).isDirectory() ? walk(p) : [p] })
const spec = /(?:from\s+|import\s*\(\s*|import\s+|require\s*\(\s*|new URL\(\s*)['"](\.{1,2}\/[^'"]+)['"]/g
const bad = []
// Tests and their helpers never enter the image (.dockerignore), so only what ships is read.
const ships = (f) => /\.(ts|tsx|js|jsx|mts|mjs)$/.test(f) && !/\.test\.tsx?$/.test(f) && !f.startsWith(join(src, 'test') + sep)
for (const file of walk(src).filter(ships)) {
  const text = readFileSync(file, 'utf8')
  for (const m of text.matchAll(spec)) {
    const target = resolve(file, '..', m[1].replace(/\?.*$/, ''))
    const rel = relative(root, target).split(sep).join('/')
    const outside = !target.startsWith(src + sep)
    const hit = ignored.find((e) => rel === e || rel.startsWith(e + '/'))
    if (outside || hit) bad.push(`${relative(root, file)} imports '${m[1]}' -> ${rel}${hit ? ` (.dockerignore: ${hit})` : ' (outside frontend/src)'}`)
  }
}
if (bad.length) { console.error(bad.join('\n')); process.exit(1) }
console.log('ok')
