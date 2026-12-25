// The route + tab inventory, read from the real router (src/App.tsx) and the page sources, never from the side menu.
// Pure functions over the filesystem so the same code feeds the matrix writer, the parity guard and the Playwright sweep.
import { readFileSync, readdirSync, statSync, existsSync } from 'node:fs'
import { join, dirname, relative } from 'node:path'
import { fileURLToPath } from 'node:url'
import ts from 'typescript'

export const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..')
const src = join(root, 'src')

const read = (file) => readFileSync(file, 'utf8')
const parse = (file) => ts.createSourceFile(file, read(file), ts.ScriptTarget.Latest, true, file.endsWith('x') ? ts.ScriptKind.TSX : ts.ScriptKind.TS)

function walk(dir, out = []) {
  for (const entry of readdirSync(dir)) {
    if (entry === 'node_modules') continue
    const path = join(dir, entry)
    if (statSync(path).isDirectory()) walk(path, out)
    else if (/\.(ts|tsx)$/.test(entry) && !/\.(test|spec)\.tsx?$/.test(entry)) out.push(path)
  }
  return out
}

/** `@/x/y` to an absolute file, trying the usual extensions and index files. */
export function resolveImport(spec, from) {
  let base
  if (spec.startsWith('@/')) base = join(src, spec.slice(2))
  else if (spec.startsWith('.')) base = join(dirname(from), spec)
  else return null
  for (const candidate of [base + '.tsx', base + '.ts', join(base, 'index.tsx'), join(base, 'index.ts')]) if (existsSync(candidate) && statSync(candidate).isFile()) return candidate
  return null
}

function importsOf(file) {
  const sf = parse(file)
  const out = []
  const visit = (node) => {
    if (ts.isImportDeclaration(node) && ts.isStringLiteral(node.moduleSpecifier)) out.push(node.moduleSpecifier.text)
    if (ts.isCallExpression(node) && node.expression.kind === ts.SyntaxKind.ImportKeyword && node.arguments[0] && ts.isStringLiteral(node.arguments[0])) out.push(node.arguments[0].text)
    ts.forEachChild(node, visit)
  }
  visit(sf)
  return out.map((s) => resolveImport(s, file)).filter(Boolean)
}

/** Reads App.tsx: every <Route>, its absolute path, the guard wrappers and the page component behind it. */
export function readRoutes() {
  const appFile = join(src, 'App.tsx')
  const sf = parse(appFile)
  const componentFile = {}
  const visitDecl = (node) => {
    if (ts.isImportDeclaration(node) && node.importClause && ts.isStringLiteral(node.moduleSpecifier)) {
      const file = resolveImport(node.moduleSpecifier.text, appFile)
      const names = []
      if (node.importClause.name) names.push(node.importClause.name.text)
      const nb = node.importClause.namedBindings
      if (nb && ts.isNamedImports(nb)) nb.elements.forEach((e) => names.push(e.name.text))
      if (file) names.forEach((n) => (componentFile[n] = file))
    }
    if (ts.isVariableDeclaration(node) && ts.isIdentifier(node.name) && node.initializer) {
      const text = node.initializer.getText(sf)
      const m = text.match(/import\(\s*['"]([^'"]+)['"]\s*\)/)
      if (m && /lazy\(/.test(text)) {
        const file = resolveImport(m[1], appFile)
        if (file) componentFile[node.name.text] = file
      }
    }
    ts.forEachChild(node, visitDecl)
  }
  visitDecl(sf)
  // Wrapper components declared in App.tsx itself (WorkRoute, LeadRoute, HomeRoute, ...): they stand for the page components they render.
  const wrappers = {}
  sf.statements.filter(ts.isFunctionDeclaration).forEach((fn) => {
    if (!fn.name || !fn.body) return
    const used = []
    const v = (n) => { if ((ts.isJsxOpeningElement(n) || ts.isJsxSelfClosingElement(n)) && /^[A-Z]/.test(n.tagName.getText(sf)) && componentFile[n.tagName.getText(sf)] && !componentFile[n.tagName.getText(sf)].includes('/components/ui/')) used.push(n.tagName.getText(sf)); ts.forEachChild(n, v) }
    v(fn.body)
    if (used.length) wrappers[fn.name.text] = used
  })
  const expand = (name) => (wrappers[name] ? wrappers[name].flatMap(expand) : [name])

  const routes = []
  const attr = (el, name) => {
    const a = el.attributes.properties.find((p) => ts.isJsxAttribute(p) && p.name.text === name)
    if (!a || !a.initializer) return null
    if (ts.isStringLiteral(a.initializer)) return a.initializer.text
    return a.initializer
  }
  const tagName = (n) => (ts.isJsxElement(n) ? n.openingElement.tagName.getText(sf) : ts.isJsxSelfClosingElement(n) ? n.tagName.getText(sf) : null)
  const opening = (n) => (ts.isJsxElement(n) ? n.openingElement : n)

  function jsxIn(node, cb) {
    const walkJ = (n) => {
      if ((ts.isJsxElement(n) || ts.isJsxSelfClosingElement(n)) && tagName(n) === 'Routes') return
      if (ts.isJsxElement(n) || ts.isJsxSelfClosingElement(n)) cb(n)
      ts.forEachChild(n, walkJ)
    }
    walkJ(node)
  }

  function handle(route, ctx) {
    const op = opening(route)
    const rawPath = attr(op, 'path')
    // `{['/a', '/b'].map((path) => <Route path={path} .../>)}`: the path is the mapped value, one route per entry.
    const path = typeof rawPath === 'string' ? rawPath : ctx.pathOverride ?? null
    const elementExpr = attr(op, 'element')
    const layoutShell = elementExpr && typeof elementExpr !== 'string' && /AppShell/.test(elementExpr.getText(sf))
    const next = { ...ctx, shell: ctx.shell || !!layoutShell }
    if (typeof path === 'string' && path !== '*' && elementExpr && typeof elementExpr !== 'string') {
      const guards = []
      const comps = []
      let permissions = []
      let features = []
      jsxIn(elementExpr, (el) => {
        const tag = tagName(el)
        const o = opening(el)
        if (/^Require/.test(tag)) {
          guards.push(tag)
          const any = attr(o, 'any')
          if (any && typeof any !== 'string') {
            const strings = []
            const v = (n) => { if (ts.isStringLiteral(n)) strings.push(n.text); ts.forEachChild(n, v) }
            v(any)
            if (tag === 'RequirePermission') permissions = permissions.concat(strings)
            if (tag === 'RequireFeature') features = features.concat(strings)
          }
        } else if (/^[A-Z]/.test(tag) && !['Suspense', 'Navigate'].includes(tag) && (componentFile[tag] || wrappers[tag]) && !(componentFile[tag] ?? '').includes('/components/ui/')) expand(tag).forEach((c) => comps.push(c))
      })
      const redirect = (() => { let to = null; jsxIn(elementExpr, (el) => { if (tagName(el) === 'Navigate') { const t = attr(opening(el), 'to'); to = typeof t === 'string' ? t : '(computed)' } }); return to })()
      routes.push({
        path: path.startsWith('/') ? path : '/' + path,
        group: path.startsWith('/platform') && path !== '/platform/login' ? 'platform' : next.shell ? 'workspace' : 'public',
        guards, permissions, features,
        components: [...new Set(comps)],
        files: [...new Set(comps)].map((c) => relative(root, componentFile[c])),
        redirectTo: redirect,
      })
    }
    // children: nested <Route>, and Routes inside the element of the "*" route
    const children = ts.isJsxElement(route) ? route.children : []
    children.forEach((c) => visitRoutes(c, next))
    if (elementExpr && typeof elementExpr !== 'string') {
      const w = (n) => { if ((ts.isJsxElement(n)) && tagName(n) === 'Routes') visitRoutes(n, next); else ts.forEachChild(n, w) }
      w(elementExpr)
    }
  }
  function visitRoutes(node, ctx) {
    if (ts.isJsxElement(node) || ts.isJsxSelfClosingElement(node)) {
      const tag = tagName(node)
      if (tag === 'Route') return handle(node, ctx)
      if (tag === 'Routes' && ts.isJsxElement(node)) return node.children.forEach((c) => visitRoutes(c, ctx))
    }
    if (ts.isJsxFragment(node)) return node.children.forEach((c) => visitRoutes(c, ctx))
    if (ts.isJsxExpression(node) && node.expression) {
      const walkE = (n) => {
        if (ts.isCallExpression(n) && ts.isPropertyAccessExpression(n.expression) && n.expression.name.text === 'map' && ts.isArrayLiteralExpression(n.expression.expression)) {
          const values = n.expression.expression.elements.filter(ts.isStringLiteral).map((e) => e.text)
          const fn = n.arguments[0]
          if (fn && (ts.isArrowFunction(fn) || ts.isFunctionExpression(fn))) values.forEach((v) => { const inner = (m) => { if (ts.isJsxElement(m) || ts.isJsxSelfClosingElement(m)) visitRoutes(m, { ...ctx, pathOverride: v }); else ts.forEachChild(m, inner) }; inner(fn.body) })
          return
        }
        if (ts.isJsxElement(n) || ts.isJsxSelfClosingElement(n) || ts.isJsxFragment(n)) visitRoutes(n, ctx); else ts.forEachChild(n, walkE)
      }
      walkE(node.expression)
    }
  }
  const find = (n) => {
    if ((ts.isJsxElement(n) && tagName(n) === 'Routes')) { visitRoutes(n, { shell: false }); return }
    ts.forEachChild(n, find)
  }
  find(sf)
  // De-duplicate (an element nested in both the route and the Routes walk) and keep the first.
  const seen = new Set()
  return routes.filter((r) => (seen.has(r.path + r.group) ? false : (seen.add(r.path + r.group), true)))
}

/** Tab / section keys declared in a source: arrays named like tabs, sections, slides, steps, and `<Tabs items>` literals. */
export function tabsInFile(file) {
  const sf = parse(file)
  const found = new Map()
  const add = (name, keys) => { if (keys.length) found.set(name, [...new Set([...(found.get(name) ?? []), ...keys])]) }
  const strings = (n) => { const out = []; const v = (x) => { if (ts.isStringLiteral(x) || ts.isNoSubstitutionTemplateLiteral(x)) out.push(x.text); ts.forEachChild(x, v) }; v(n); return out }
  const visit = (node) => {
    if (ts.isVariableDeclaration(node) && ts.isIdentifier(node.name) && node.initializer && /^(tabs?|TABS|[A-Z_]*TABS|sections?|SECTIONS|slides?|SLIDES|views?|VIEWS)$/i.test(node.name.text) && !node.name.text.startsWith('use')) {
      const keys = []
      const arrays = []
      const v = (x) => { if (ts.isArrayLiteralExpression(x)) arrays.push(x); ts.forEachChild(x, v) }
      v(node.initializer)
      arrays.forEach((a) => a.elements.forEach((e) => { if (ts.isStringLiteral(e)) keys.push(e.text) }))
      add(node.name.text, keys)
    }
    if ((ts.isJsxSelfClosingElement(node) || ts.isJsxOpeningElement(node)) && node.tagName.getText(sf) === 'Tabs') {
      const items = node.attributes.properties.find((p) => ts.isJsxAttribute(p) && p.name.text === 'items')
      if (items && items.initializer) {
        const keys = []
        const v = (x) => { if (ts.isPropertyAssignment(x) && x.name.getText(sf) === 'key' && ts.isStringLiteral(x.initializer)) keys.push(x.initializer.text); ts.forEachChild(x, v) }
        v(items.initializer)
        if (!keys.length) strings(items.initializer).forEach((s) => keys.push(s))
        add('<Tabs items>', keys)
      }
    }
    ts.forEachChild(node, visit)
  }
  visit(sf)
  return [...found.entries()].map(([name, keys]) => ({ name, keys }))
}

/** For each route: the tab declarations found in its page file and in the components it imports (two levels), so a sub-page cannot be forgotten. */
export function inventory() {
  const routes = readRoutes()
  const graph = new Map()
  const importsCached = (f) => graph.get(f) ?? (graph.set(f, importsOf(f)), graph.get(f))
  const rows = routes.map((route) => {
    const files = route.files.map((f) => join(root, f))
    const reach = new Set(files)
    let frontier = files
    for (let depth = 0; depth < 2; depth++) {
      const next = []
      for (const f of frontier) for (const dep of importsCached(f)) if (!reach.has(dep) && !dep.includes('/components/ui/') && !dep.includes('/i18n/') && !dep.includes('/lib/')) { reach.add(dep); next.push(dep) }
      frontier = next
    }
    const tabs = []
    for (const f of reach) for (const t of tabsInFile(f)) tabs.push({ source: relative(root, f), ...t })
    return { ...route, tabs, reach: [...reach].map((f) => relative(root, f)) }
  })
  // Page files that no route reaches: a page that exists and cannot be opened is a forgotten page.
  const reachable = new Set(rows.flatMap((r) => r.files))
  const pageFiles = walk(join(src, 'pages')).map((f) => relative(root, f)).filter((f) => !f.includes('/pages/dev/') || true)
  const reachableDeep = new Set()
  const stack = [...rows.flatMap((r) => r.files.map((f) => join(root, f)))]
  while (stack.length) { const f = stack.pop(); if (reachableDeep.has(f)) continue; reachableDeep.add(f); importsCached(f).forEach((d) => stack.push(d)) }
  const orphans = pageFiles.filter((f) => !reachableDeep.has(join(root, f)) && !reachable.has(f))
  return { rows, orphans }
}
