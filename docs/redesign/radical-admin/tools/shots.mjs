import { chromium } from '/home/claude/wt/radical-admin/frontend/node_modules/@playwright/test/index.mjs'
import { existsSync } from 'node:fs'
const [,, prefix, base, ...routes] = process.argv
const API='http://127.0.0.1:18731'
const r = await fetch(API+'/api/v1/platform/auth/login',{method:'POST',headers:{'Content-Type':'application/json',Accept:'application/json'},body:JSON.stringify({email:'owner@e2e.test',password:'Password123!'})})
const token=(await r.json()).data?.token; if(!token){console.log('no token');process.exit(1)}
const launch = () => chromium.launch({executablePath:process.env.CHROME||'/usr/bin/google-chrome',args:['--no-sandbox','--disable-gpu','--disable-dev-shm-usage','--js-flags=--max-old-space-size=512']})
for (const [w,h,tag] of [[390,844,'390'],[1440,900,'1440']]) {
  for (const route of routes) {
    const name = route.replace(/[^a-z0-9]+/gi,'_').replace(/^_|_$/g,'')||'home'
    const path = `/home/claude/wt/radical-admin/docs/redesign/radical-admin/${prefix}-${name}-${tag}.png`
    if (existsSync(path)) continue
    for (let attempt=1; attempt<=3; attempt++) {
      let b
      try {
        b = await launch()
        const ctx = await b.newContext({viewport:{width:w,height:h},locale:'ar-SA',extraHTTPHeaders:{'Accept-Language':'ar'}})
        await ctx.addInitScript(t=>{localStorage.setItem('leadflow.token',t)},token)
        await ctx.route(/^https?:\/\/(?!127\.0\.0\.1)/, (rt) => rt.abort())
        const p = await ctx.newPage()
        await p.goto(base+route,{waitUntil:'load',timeout:150000}).catch((e)=>console.log('goto',e.message.slice(0,80)))
        await p.waitForTimeout(9000)
        const over = await p.evaluate(()=>document.documentElement.scrollWidth>document.documentElement.clientWidth)
        await p.screenshot({path,fullPage:true,animations:'disabled',timeout:120000})
        console.log(prefix,tag,route,'hscroll=',over,'attempt',attempt)
        await b.close(); break
      } catch (e) { console.log('retry',route,tag,attempt,String(e.message).slice(0,60)); try{await b?.close()}catch{} }
    }
  }
}
