import { chromium } from '/home/claude/wt/radical-admin/frontend/node_modules/@playwright/test/index.mjs'
const [,, prefix, base, ...routes] = process.argv
const API='http://127.0.0.1:18731'
const r = await fetch(API+'/api/v1/platform/auth/login',{method:'POST',headers:{'Content-Type':'application/json',Accept:'application/json'},body:JSON.stringify({email:'owner@e2e.test',password:'Password123!'})})
const j = await r.json(); const token=j.data?.token; if(!token){console.log(JSON.stringify(j).slice(0,300));process.exit(1)}
const b = await chromium.launch({executablePath:process.env.CHROME||'/usr/bin/google-chrome',args:['--no-sandbox','--disable-gpu','--disable-dev-shm-usage','--js-flags=--max-old-space-size=512']})
for (const [w,h,tag] of [[390,844,'390'],[1440,900,'1440']]) {
  const ctx = await b.newContext({viewport:{width:w,height:h},locale:'ar-SA',extraHTTPHeaders:{'Accept-Language':'ar'}})
  await ctx.addInitScript(t=>{localStorage.setItem('leadflow.token',t)},token)
  await ctx.route(/^https?:\/\/(?!127\.0\.0\.1)/, (r) => r.abort())
  const p = await ctx.newPage()
  for (const route of routes) {
    await p.goto(base+route,{waitUntil:'load',timeout:150000}).catch((e)=>console.log('goto',e.message.slice(0,80)))
    await p.waitForTimeout(9000)
    const name = route.replace(/[^a-z0-9]+/gi,'_').replace(/^_|_$/g,'')||'home'
    const over = await p.evaluate(()=>document.documentElement.scrollWidth>document.documentElement.clientWidth)
    try { await p.screenshot({path:`/home/claude/wt/radical-admin/docs/redesign/radical-admin/${prefix}-${name}-${tag}.png`,fullPage:true,animations:'disabled',timeout:120000}) } catch (e) { console.log('shot failed',route,e.message.slice(0,80)) }
    console.log(tag,route,'hscroll=',over, p.url())
  }
  await ctx.close()
}
await b.close()
